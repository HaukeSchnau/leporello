<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\SiteFiles;

/** When each media file got the version it has, unless an adoption found it there. Only the Change log knows, so it is read once per render, and only for a template that asks. */
final class Replacements
{
    /** @var array<string, string>|null media ID => the moment on the Site's wall clock, as a date Field stores it */
    private ?array $moments = null;

    public function __construct(private readonly SiteFiles $site) {}

    public function of(string $media): ?string
    {
        return ($this->moments ??= $this->read())[$media] ?? null;
    }

    /** @return array<string, string> */
    private function read(): array
    {
        $log = new ChangeLog("{$this->site->content}/.changes/log", new AtomicFiles("{$this->site->content}/.changes/tmp"));
        $zone = $this->site->config()->zone;
        $moments = [];
        foreach ($log->dated() as [$at, $media, $change]) {
            if (in_array($change->field ?? null, ['$media', '$file'], true)) {
                $moments[$media] = (new \DateTimeImmutable($at))->setTimezone($zone)->format('Y-m-d\TH:i');
            }
        }

        return $moments;
    }
}
