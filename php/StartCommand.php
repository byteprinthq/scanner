<?php

declare(strict_types=1);

namespace Scanner;

use Pterodactyl\Models\Server;
use Scanner\Models\Look;

/** The start command with the values people filled in. */
final class StartCommand
{
    public static function look(Look $look, Server $server): void
    {
        $parts = [$server->startup, ...$server->variables()->get()->map(fn ($one): string => (string) ($one->server_value ?? $one->default_value))->all()];
        $all = implode("\n", $parts);
        $proof = self::proof($all);
        if ($proof !== null) {
            Finds::note($look, null, new Hit('start', 'likely', null, $proof), sha1($all));
        }
    }

    public static function proof(string $all): ?string
    {
        if (preg_match('~stratum2?\+(?:tcp|ssl)://|\bxmrig\b|/dev/tcp/|\bn(?:c|cat)\s+-e\s|--donate-level\b~i', $all, $found, PREG_OFFSET_CAPTURE)) {
            return Marks::around($all, $found[0][1], strlen($found[0][0]));
        }

        return Inspector::runs($all);
    }
}
