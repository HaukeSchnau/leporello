<?php

declare(strict_types=1);

namespace Leporello\Mail;

/** The client's mailbox the Site sends through, as the config names it. Its password lives in `storage/`. */
final readonly class Smtp
{
    /** @param 'starttls'|'tls' $encryption STARTTLS after connecting, or TLS from the first byte */
    public function __construct(
        public string $host,
        public int $port,
        public string $user,
        public string $from,
        public string $encryption,
    ) {}
}
