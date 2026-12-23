<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\ContentError;

/** A step down that its migration does not have. Content goes back past it only by restoring a snapshot. */
final class IrreversibleMigration extends ContentError {}
