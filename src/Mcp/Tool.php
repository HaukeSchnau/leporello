<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\Users\AssistantToken;
use Leporello\Users\NotYours;

/** One MCP tool. Its name is the same on every Site; what it reads comes from the Site's Schema and Content. */
interface Tool
{
    /** @return array{name: string, title: string, description: string, inputSchema: array<string, mixed>, outputSchema: array<string, mixed>, annotations: array<string, bool>} */
    public function definition(): array;

    /**
     * @return array<string, mixed> the structured result, which matches the output schema
     * @throws ToolError for a mistake the Assistant can fix
     * @throws NotYours when the person it works for may not change that
     */
    public function call(\stdClass $arguments, AssistantToken $caller): array;
}
