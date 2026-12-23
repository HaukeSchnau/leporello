<?php

declare(strict_types=1);

namespace Leporello\Mail;

/** A plain-text mail to one person. */
final readonly class Message
{
    /**
     * @param ?string $replyTo where an answer goes, such as the person who sent a form
     * @throws MailError when $to or $replyTo is no address, so nothing can smuggle a header or a second recipient in
     */
    public function __construct(
        public string $to,
        public string $subject,
        public string $text,
        public ?string $replyTo = null,
    ) {
        if (!self::isAddress($to) || ($replyTo !== null && !self::isAddress($replyTo)) || preg_match('/[\r\n]/', $subject) === 1) {
            throw new MailError('A mail needs one address, at most one address to reply to, and a one-line subject.');
        }
    }

    /** One address and nothing else: no display name, no list, no line break. */
    private static function isAddress(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false && preg_match('/[\s,;<>"]/', $address) !== 1;
    }

    /** The mail as DATA sends it, before dot-stuffing: headers, then the text as quoted-printable UTF-8. */
    public function toMime(string $from): string
    {
        $domain = substr($from, (int) strrpos($from, '@') + 1);
        $headers = [
            'Date' => gmdate('D, d M Y H:i:s +0000'),
            'From' => $from,
            'To' => $this->to,
            ...($this->replyTo === null ? [] : ['Reply-To' => $this->replyTo]),
            'Subject' => '=?UTF-8?B?' . base64_encode($this->subject) . '?=',
            'Message-ID' => '<' . bin2hex(random_bytes(16)) . "@$domain>",
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'quoted-printable',
        ];
        $head = '';
        foreach ($headers as $name => $value) {
            $head .= "$name: $value\r\n";
        }

        return $head . "\r\n" . quoted_printable_encode((string) preg_replace('/\r?\n/', "\r\n", $this->text)) . "\r\n";
    }
}
