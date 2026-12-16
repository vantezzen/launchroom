<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a token was created: Settings → Tokens & CLI, a CLI sign-in, an AI
 * app's sign-in to the MCP server (docs/16 §7.7), or Settings → Tokens &
 * CLI (For CI) (a team-owned robot, docs/16 §1.4).
 */
enum ApiTokenClient: string
{
    case Dashboard = 'dashboard';
    case Cli = 'cli';
    case Mcp = 'mcp';
    case Robot = 'robot';
}
