<?php

declare(strict_types=1);

namespace Leporello\Backup;

/** An answer of the backup endpoint did not arrive whole. Asking again goes on after its last good piece. */
final class CutShort extends \RuntimeException {}
