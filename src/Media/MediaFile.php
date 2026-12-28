<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\Content\Ids;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Schema\Field;
use Leporello\Schema\Text;

/**
 * One `media.json`: the record of a file in the library, always written in this key order. `file`
 * names the current version's bytes in the file's folder. The metadata are Fields of the file, held
 * and translated as a Page holds its Fields.
 *
 * @phpstan-import-type Version from Upload
 */
final readonly class MediaFile
{
    private const array KEYS = ['format', 'id', 'file', 'fields', 'translations'];

    /** @param Version $file */
    private function __construct(
        public int $format,
        public string $id,
        private array $file,
        private \stdClass $fields,
        private ?\stdClass $translations,
    ) {}

    /** Whether a media file has the Field: one of fields(), or the photo's point, which a record from before it lacks. */
    public static function hasField(string $name): bool
    {
        return $name === Focus::NAME || isset(self::fields()[$name]);
    }

    /** @return array<string, Field> the texts every media file has, by name, in their stored order */
    public static function fields(): array
    {
        return [
            'title' => Text::make('title', 'Titel'),
            'alt' => Text::make('alt', 'Beschreibung'),
            'caption' => Text::make('caption', 'Bildunterschrift')->multiline(),
            'credit' => Text::make('credit', 'Foto oder Grafik von'),
        ];
    }

    /**
     * The Fields a person edits on the file: a document has a title and nothing about pictures, but for what it holds already.
     *
     * @return array<string, Field>
     */
    public static function fieldsOf(self $file): array
    {
        return $file->file()['type'] === 'application/pdf'
            ? array_filter(self::fields(), static fn (Field $field): bool => $field->name === 'title' || $file->field($field->name) !== null)
            : self::fields();
    }

    /** @param Version $version */
    public static function new(int $format, string $id, array $version, ?string $title = null): self
    {
        return new self($format, $id, $version, (object) (['title' => $title] + array_map(static fn () => null, self::fields())), null);
    }

    public static function fromJson(string $json, string $path): self
    {
        try {
            return self::fromDecoded(Json::decode($json), $path);
        } catch (\JsonException $e) {
            throw new ContentError("$path is not valid JSON: {$e->getMessage()}");
        }
    }

    public static function fromDecoded(mixed $record, string $path): self
    {
        if (!$record instanceof \stdClass) {
            throw new ContentError("$path must hold a JSON object.");
        }
        $unknown = array_diff(array_keys(get_object_vars($record)), self::KEYS);
        if ($unknown !== []) {
            throw new ContentError("$path has unknown keys: " . implode(', ', $unknown) . '.');
        }
        $translations = $record->translations ?? null;
        if (
            !is_int($record->format ?? null)
            || !is_string($record->id ?? null) || !Ids::isMedia($record->id)
            || !($record->fields ?? null) instanceof \stdClass
            || !($translations === null || $translations instanceof \stdClass)
        ) {
            throw new ContentError("$path needs format, an md_ id, file and fields.");
        }

        return new self($record->format, $record->id, self::version($record->file ?? null, "$path file"), $record->fields, $translations);
    }

    /**
     * A version as a record names it. Its name is joined to the file's folder, so it must be one the
     * library chose.
     *
     * @return Version
     */
    public static function version(mixed $file, string $at): array
    {
        $keys = $file instanceof \stdClass ? array_keys(get_object_vars($file)) : [];
        $name = $file instanceof \stdClass ? $file->name ?? null : null;
        $type = $file instanceof \stdClass ? $file->type ?? null : null;
        $image = is_string($type) && Upload::kind($type) === 'image';
        if (
            !$file instanceof \stdClass
            || $keys !== ($image ? ['name', 'type', 'size', 'width', 'height'] : ['name', 'type', 'size'])
            || !is_string($name) || preg_match(Upload::STORED_NAME, $name) !== 1
            || !is_string($type) || !str_ends_with($name, '.' . (Upload::EXTENSIONS[$type] ?? '?'))
            || !is_int($file->size)
            || ($image && (!is_int($file->width) || !is_int($file->height)))
        ) {
            throw new ContentError("$at must be {name, type, size}, and width and height for an image, with a name the library chose.");
        }
        $version = ['name' => $name, 'type' => $type, 'size' => $file->size];

        return $image ? $version + ['width' => $file->width, 'height' => $file->height] : $version;
    }

    /**
     * Why $to cannot replace $from, or null when it can. A replacement keeps the file's kind, because
     * a Page shows each kind differently; a file of another kind is a new file.
     *
     * @param Version $from
     * @param Version $to
     */
    public static function replacementProblem(array $from, array $to): ?string
    {
        [$from, $to] = [Upload::kind($from['type']), Upload::kind($to['type'])];

        return $from === $to ? null : 'replaces ' . Upload::KINDS[$from] . ' with ' . Upload::KINDS[$to] . '; import it as a new file instead';
    }

    /** @return Version */
    public function file(): array
    {
        return $this->file;
    }

    /** @param Version $file */
    public function withFile(array $file): self
    {
        return new self($this->format, $this->id, $file, $this->fields, $this->translations);
    }

    public function field(string $name): mixed
    {
        return $this->fields->{$name} ?? null;
    }

    /** A Field's value in $lang: its Translation's, or the stored one when it has none. */
    public function fieldIn(string $name, string $lang): mixed
    {
        $translation = $this->translation($lang, $name);

        return $translation instanceof \stdClass ? $translation->value ?? null : $this->field($name);
    }

    /** @return array<string, mixed> every stored Field value by name */
    public function storedFields(): array
    {
        $fields = [];
        foreach (get_object_vars($this->fields) as $name => $value) {
            $fields[(string) $name] = $value;
        }

        return $fields;
    }

    public function withField(string $name, mixed $value): self
    {
        $fields = clone $this->fields;
        $fields->{$name} = $value;

        return new self($this->format, $this->id, $this->file, $fields, $this->translations);
    }

    /** @return array<string, mixed> each language's Translations, as stored, by language */
    public function translations(): array
    {
        $translations = [];
        foreach (get_object_vars($this->translations ?? new \stdClass()) as $lang => $byField) {
            $translations[(string) $lang] = $byField;
        }

        return $translations;
    }

    /** The Translation of a Field, `null` when there is none. */
    public function translation(string $lang, string $field): mixed
    {
        $byField = $this->translations->{$lang} ?? null;

        return $byField instanceof \stdClass ? $byField->{$field} ?? null : null;
    }

    /** A Translation set at the end of its language, or removed by `null`. An empty language and block go. */
    public function withTranslation(string $lang, string $field, mixed $translation): self
    {
        $translations = $this->translations === null ? new \stdClass() : clone $this->translations;
        $byField = $translations->{$lang} ?? null;
        $byField = $byField instanceof \stdClass ? clone $byField : new \stdClass();
        if ($translation === null) {
            unset($byField->{$field});
        } else {
            $byField->{$field} = $translation;
        }
        if (get_object_vars($byField) === []) {
            unset($translations->{$lang});
        } else {
            $translations->{$lang} = $byField;
        }

        return new self($this->format, $this->id, $this->file, $this->fields, get_object_vars($translations) === [] ? null : $translations);
    }

    public function toJson(): string
    {
        $record = ['format' => $this->format, 'id' => $this->id, 'file' => $this->file, 'fields' => $this->fields];
        if ($this->translations !== null) {
            $record['translations'] = $this->translations;
        }

        return Json::encode($record);
    }

    /** The record as a `$media` change holds it. */
    public function decoded(): \stdClass
    {
        $decoded = Json::decode($this->toJson());

        return $decoded instanceof \stdClass ? $decoded : throw new \LogicException('A record encodes as an object.');
    }
}
