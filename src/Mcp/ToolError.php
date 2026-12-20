<?php

declare(strict_types=1);

namespace Leporello\Mcp;

/** A tool call the Assistant can fix, answered as a tool result with `isError` and this message. */
final class ToolError extends \RuntimeException {}
