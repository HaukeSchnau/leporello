<?php

declare(strict_types=1);

namespace Leporello\Deploy;

/** A Deploy that stopped, with what to do about it. */
final class DeployError extends \RuntimeException
{
    /** @param array<string, mixed> $details printed beside the message, such as the preflight's report */
    public function __construct(string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
