<?php

declare(strict_types=1);

namespace MemoryDown\Auth;

use MemoryDown\Users\User;

/**
 * Who an MCP request acts as, and whether its credential may write.
 *
 * An OAuth access token gets the full tool set. The static read-only MCP token
 * of a server-to-server client gets a server without the write tools, so the
 * flag decides which server is built, not what a tool call may do.
 */
final class McpActor
{
    public function __construct(
        public readonly User $user,
        public readonly bool $readOnly,
    ) {
    }
}
