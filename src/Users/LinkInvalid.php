<?php

declare(strict_types=1);

namespace Leporello\Users;

/** A password link that opens nothing: unknown, used, expired, replaced or voided by disabling. */
final class LinkInvalid extends AccountError {}
