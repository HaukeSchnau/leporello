<?php

declare(strict_types=1);

namespace Leporello\Forms;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Json;
use Leporello\Mail\Mailer;
use Leporello\Mail\Message;
use Leporello\Render\Renderer;
use Leporello\Schema\Form;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * Where a visitor's form post goes. A post that gets past the spam defences and its Fields' rules
 * is stored as a submission, then sent as one notification to the form's mailbox, with the visitor's
 * address as Reply-To. The visitor gets no mail.
 *
 * The defences, in the order they run: the limits (see Limits), counted for every post; the
 * honeypot, a Field people never see; and the token the form was shown with, which signs when it
 * was shown, so a post sooner than a person fills a form in, or one with a forged or day-old token,
 * is refused.
 *
 * A submission is `storage/forms/<form>/fs_<ULID>.json`: `{id, form, path, receivedAt, fields,
 * notified}`. `fields` holds each Field's value as Content would, `null` when empty and `true` for
 * a ticked toggle. `notified` turns true once the mailbox took the notification, so a submission
 * whose mail failed, or that came past the hourly mail limit, is still kept. The form's
 * `retentionDays` in the Schema says how long.
 */
final readonly class Inbox
{
    public const string FORM = '_lep_form';
    public const string INSTANCE = '_lep_id';
    public const string TOKEN = '_lep_t';

    /** A person needs longer than this to fill in even a short form. */
    public const int MIN_SECONDS = 3;
    private const int MAX_AGE = 86400;

    /** For a text Field without a maxLength: more than a long letter. */
    private const int MAX_CHARACTERS = 5000;

    private function __construct(private SiteFiles $site) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site);
    }

    /** The token a form shown now carries: when it was shown, signed for the form and its Section or Embed. */
    public function token(string $form, string $instance): string
    {
        $now = TestHooks::time();

        return "$now." . $this->signature($form, $instance, $now);
    }

    /**
     * Takes a form post, or returns null when the post names no form the Schema declares.
     *
     * @param array<mixed> $post the fields of the post, as PHP parsed them
     * @param string $address the client's IP address
     * @param string $path the URL path the form was sent from
     */
    public function receive(array $post, string $address, string $path): ?Outcome
    {
        [$name, $instance, $token] = [$post[self::FORM] ?? null, $post[self::INSTANCE] ?? null, $post[self::TOKEN] ?? null];
        $schema = $this->site->schema();
        if (!is_string($name) || !$schema->hasForm($name) || !(Ids::is('se', $instance) || Ids::is('em', $instance))) {
            return null;
        }
        $form = $schema->form($name);
        $entry = $form->toDump();
        $values = self::values($entry['fields'], $post);
        if (!$this->limits()->attempt($address)) {
            return new Outcome($instance, Status::Limited, $values);
        }
        if (($post[Form::HONEYPOT] ?? '') !== '') {
            return new Outcome($instance, Status::Spam);
        }
        $shownAt = $this->shownAt($name, $instance, is_string($token) ? $token : '');
        $now = TestHooks::time();
        if ($shownAt === null || $now - $shownAt > self::MAX_AGE) {
            return new Outcome($instance, Status::Stale, $values);
        }
        if ($now - $shownAt < self::MIN_SECONDS) {
            return new Outcome($instance, Status::TooFast, $values);
        }
        $lang = Renderer::language($path, $schema->sourceLanguage(), $schema->translationLanguages());
        $errors = self::errors($entry['fields'], $values, $form->problems($values, $schema), $lang);
        if ($errors !== []) {
            return new Outcome($instance, Status::Invalid, $values, $errors);
        }
        if (!$this->limits()->receive()) {
            return new Outcome($instance, Status::Limited, $values);
        }

        $this->store($name, $entry, $path, $values, $now);

        return new Outcome($instance, Status::Sent);
    }

    /**
     * Stores the submission, then sends its notification and records that it went out. A failed
     * send leaves the stored submission as the safety net.
     *
     * @param array{label: string, recipient: ?string, fields: list<array<string, mixed>>} $entry the form's dump entry
     * @param array<string, string|bool|null> $values
     */
    private function store(string $name, array $entry, string $path, array $values, int $now): void
    {
        $id = Ids::new('fs');
        $file = $this->site->storage("forms/$name") . "/$id.json";
        $files = new AtomicFiles($this->site->storage('tmp'));
        $submission = ['id' => $id, 'form' => $name, 'path' => $path, 'receivedAt' => gmdate('Y-m-d\TH:i:s\Z', $now), 'fields' => (object) $values, 'notified' => false];
        $files->replace($file, Json::encode($submission));

        try {
            Mailer::of($this->site)->send($this->notification($entry, $path, $values, $now));
        } catch (\Throwable $e) {
            error_log("Leporello: the notification of $id was not sent: {$e->getMessage()}");

            return;
        }
        $files->replace($file, Json::encode(array_replace($submission, ['notified' => true])));
    }

    /**
     * The mail to the form's mailbox: a fixed subject, each Field's label and value in the text, and
     * the first email Field's value as Reply-To. Nothing the visitor typed reaches another header.
     *
     * @param array{label: string, recipient: ?string, fields: list<array<string, mixed>>} $entry
     * @param array<string, string|bool|null> $values
     */
    private function notification(array $entry, string $path, array $values, int $now): Message
    {
        $config = $this->site->config();
        $replyTo = null;
        $text = "Über das Formular „{$entry['label']}“ auf " . $config->origin() . "$path kam eine Nachricht:\n";
        foreach ($entry['fields'] as $field) {
            $name = is_string($field['name'] ?? null) ? $field['name'] : '';
            $value = $values[$name] ?? null;
            if ($field['type'] === 'email' && is_string($value)) {
                $replyTo ??= $value;
            }
            $shown = match (true) {
                $value === null => '–',
                $value === true => 'Ja',
                $field['type'] === 'select' => self::optionLabel($field, (string) $value),
                default => (string) $value,
            };
            $label = is_string($field['label'] ?? null) ? $field['label'] : $name;
            $text .= "\n$label:\n$shown\n";
        }
        $received = (new \DateTimeImmutable("@$now"))->setTimezone($config->zone)->format('d.m.Y, H:i');
        $text .= "\n–\nEingegangen am $received. " . ($replyTo === null ? '' : 'Eine Antwort auf diese Mail geht an den Absender. ')
            . 'Das Panel bewahrt die Nachricht auf.' . "\n";

        return new Message((string) $entry['recipient'], "Neue Nachricht: {$entry['label']}", $text, $replyTo);
    }

    /**
     * Each Field's value from the post, as Content stores it: text trimmed, its line breaks `\n`, and
     * `null` when empty; a ticked toggle `true`.
     *
     * @param list<array<string, mixed>> $fields the form's Fields in the dump
     * @param array<mixed> $post
     * @return array<string, string|bool|null>
     */
    private static function values(array $fields, array $post): array
    {
        $values = [];
        foreach ($fields as $field) {
            $name = is_string($field['name'] ?? null) ? $field['name'] : '';
            $sent = $post[$name] ?? null;
            if ($field['type'] === 'toggle') {
                $values[$name] = $sent === null || $sent === '' ? null : true;
                continue;
            }
            $text = is_string($sent) ? trim(str_replace(["\r\n", "\r"], "\n", mb_scrub($sent, 'UTF-8'))) : '';
            $values[$name] = $text === '' ? null : $text;
        }

        return $values;
    }

    /**
     * What the visitor must fix, by Field name, in the language of the Page they sent it from.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, string|bool|null> $values
     * @param list<array{field: string, message: string}> $problems
     * @return array<string, string>
     */
    private static function errors(array $fields, array $values, array $problems, string $lang): array
    {
        $say = static fn (string $german, string $english): string => $lang === 'de' ? $german : $english;
        $wrong = array_flip(array_column($problems, 'field'));
        $errors = [];
        foreach ($fields as $field) {
            $name = is_string($field['name'] ?? null) ? $field['name'] : '';
            $value = $values[$name] ?? null;
            $max = is_int($field['maxLength'] ?? null) ? $field['maxLength'] : self::MAX_CHARACTERS;
            $error = match (true) {
                !isset($wrong[$name]) && !(is_string($value) && mb_strlen($value) > $max) => null,
                $value === null => $field['type'] === 'toggle' ? $say('Bitte bestätigen.', 'Please confirm this.') : $say('Bitte ausfüllen.', 'Please fill this in.'),
                is_string($value) && mb_strlen($value) > $max => $say("Bitte höchstens $max Zeichen.", "Please use at most $max characters."),
                $field['type'] === 'email' => $say('Bitte eine E-Mail-Adresse angeben, etwa name@beispiel.de.', 'Please enter an email address, such as name@example.com.'),
                $field['type'] === 'tel' => $say('Bitte eine Telefonnummer angeben: Ziffern, Leerzeichen und + ( ) / -.', 'Please enter a phone number: digits, spaces and + ( ) / -.'),
                $field['type'] === 'select' => $say('Bitte eine der Möglichkeiten wählen.', 'Please choose one of the options.'),
                default => $say('Bitte in einer Zeile.', 'Please keep this on one line.'),
            };
            if ($error !== null) {
                $errors[$name] = $error;
            }
        }

        return $errors;
    }

    /** @param array<string, mixed> $field a select's dump entry */
    private static function optionLabel(array $field, string $value): string
    {
        foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $option) {
            if (is_array($option) && ($option['value'] ?? null) === $value && is_string($option['label'] ?? null)) {
                return $option['label'];
            }
        }

        return $value;
    }

    /** When the form was shown, if $token is one this Site signed for the form and its Section or Embed. */
    private function shownAt(string $form, string $instance, string $token): ?int
    {
        if (preg_match('/\A(\d{1,12})\.([0-9a-f]{64})\z/', $token, $match) !== 1) {
            return null;
        }
        $shownAt = (int) $match[1];

        return hash_equals($this->signature($form, $instance, $shownAt), $match[2]) ? $shownAt : null;
    }

    private function signature(string $form, string $instance, int $shownAt): string
    {
        return hash_hmac('sha256', "$form\n$instance\n$shownAt", $this->key());
    }

    /** The Site's own key for form tokens, made on first use and kept in `storage/forms/.key`. */
    private function key(): string
    {
        $file = $this->site->storage('forms') . '/.key';
        $key = @file_get_contents($file);
        if (is_string($key) && strlen($key) === 64) {
            return $key;
        }
        // Whoever creates it first wins, so two first requests agree on one key.
        (new AtomicFiles($this->site->storage('tmp')))->create($file, bin2hex(random_bytes(32)));
        $key = file_get_contents($file);
        if (!is_string($key) || strlen($key) !== 64) {
            throw new \RuntimeException('Could not read the form key.');
        }

        return $key;
    }

    private function limits(): Limits
    {
        return new Limits($this->site->storage('forms') . '/.limits.json');
    }
}
