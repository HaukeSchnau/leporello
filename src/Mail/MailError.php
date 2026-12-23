<?php

declare(strict_types=1);

namespace Leporello\Mail;

/** The Site cannot send a mail: no mailbox or password set up, the hourly limit reached, or the mailbox refused. */
final class MailError extends \RuntimeException {}
