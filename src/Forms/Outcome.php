<?php

declare(strict_types=1);

namespace Leporello\Forms;

/** What became of one form post. The Page it was sent from shows it in place of that form. */
final readonly class Outcome
{
    /**
     * @param string $instance the ID of the Section or Embed whose form was sent
     * @param array<string, string|bool|null> $values what the visitor sent, by Field name, to fill the form in again
     * @param array<string, string> $errors what to fix, by Field name, for the visitor
     */
    public function __construct(
        public string $instance,
        public Status $status,
        public array $values = [],
        public array $errors = [],
    ) {}

    public function httpStatus(): int
    {
        return match ($this->status) {
            Status::Sent => 200,
            Status::Invalid => 422,
            Status::TooFast, Status::Stale, Status::Spam => 400,
            Status::Limited => 429,
        };
    }
}
