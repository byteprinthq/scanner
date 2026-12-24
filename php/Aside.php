<?php

declare(strict_types=1);

namespace Scanner;

use Pterodactyl\Models\User;
use Scanner\Models\Find;
use Throwable;

/** Everything that was put aside, on all servers: for the owner, before Scanner is removed. */
final class Aside
{
    /** Seconds for one request; the page asks again for the rest. */
    private const int TURN = 8;

    /** @return array{files: int, servers: int} */
    public static function count(): array
    {
        $all = Find::query()->where('state', 'away')->whereNotNull('away_id');

        return ['files' => $all->clone()->distinct()->count('away_id'), 'servers' => $all->clone()->distinct()->count('server_id')];
    }

    /** @return array{done: int, failed: int, why: string|null, files: int, servers: int} */
    public static function all(bool $back, User $user): array
    {
        $until = microtime(true) + self::TURN;
        [$done, $failed, $why, $tried] = [0, 0, null, []];
        foreach (Find::query()->with('server.node')->where('state', 'away')->whereNotNull('away_id')->orderBy('id')->get()->unique('away_id') as $find) {
            if (microtime(true) > $until) {
                break;
            }
            // A node that does not answer is not waited for again and again.
            if ($find->server === null || isset($tried[$find->server->node_id])) {
                $failed++;

                continue;
            }
            try {
                $back ? Acts::back($find->server, $find, $user) : Acts::delete($find->server, $find, $user);
                $done++;
            } catch (Throwable $problem) {
                $failed++;
                $why ??= $problem->getMessage();
                $problem instanceof \Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException && $tried[$find->server->node_id] = true;
            }
        }

        return ['done' => $done, 'failed' => $failed, 'why' => $why] + self::count();
    }
}
