<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Scanner\Models\Find;
use Throwable;

/** Every ten minutes: which servers work at their limit although nobody plays. That can be a miner, and it can be a farm or a big world. */
final class Usage
{
    /** Percent of what the server may use. Without a limit, one whole core. */
    private const int BUSY = 85;

    /** Where a round that ran out of time goes on. */
    private const string NEXT = 'scanner:use:next';

    public static function look(?float $until = null): void
    {
        $until ??= INF;
        Options::fresh();
        if (in_array('busy', Options::off(), true)) {
            return;
        }
        $from = (int) Cache::pull(self::NEXT, 0);
        foreach (Node::query()->whereHas('servers')->where('id', '>=', $from)->orderBy('id')->get() as $node) {
            if (microtime(true) > $until) {
                Cache::put(self::NEXT, $node->id, 3600);

                return;
            }
            if (Round::leftOut($node->id)) {
                continue;
            }
            try {
                $answer = (array) DaemonConnection::forNode($node)->request('GET', '/api/servers')->json();
            } catch (Throwable) {
                Round::leaveOut($node->id);

                continue;
            }
            $use = [];
            foreach ($answer as $one) {
                if (($one['state'] ?? '') === 'running' && is_string($one['configuration']['uuid'] ?? null)) {
                    $use[$one['configuration']['uuid']] = (float) ($one['utilization']['cpu_absolute'] ?? 0);
                }
            }
            $before = DB::table('scanner_servers')->whereNotNull('busy_since')->pluck('busy_since', 'server_id');
            foreach (Server::query()->with(['egg', 'allocation', 'node'])->where('node_id', $node->id)->get() as $server) {
                if (! Allowed::open($server)) {
                    continue;
                }
                $busy = isset($use[$server->uuid]) && $use[$server->uuid] >= self::BUSY / 100 * ($server->cpu > 0 ? $server->cpu : 100);
                if (! $busy && ! isset($before[$server->id]) || $busy && microtime(true) > $until) {
                    continue;
                }
                // Without an answer nobody knows whether somebody plays, so nothing is claimed.
                self::one($server, $busy && Ping::count($server) === 0);
            }
        }
    }

    public static function one(Server $server, bool $alone): void
    {
        $since = DB::table('scanner_servers')->where('server_id', $server->id)->value('busy_since');
        $open = Find::query()->where('server_id', $server->id)->where('rule', 'busy')->whereIn('state', ['open', 'fine'])->first();
        if (! $alone) {
            DB::table('scanner_servers')->where('server_id', $server->id)->update(['busy_since' => null]);
            $open?->update(['state' => 'gone', 'done_at' => now()]);

            return;
        }
        if ($since === null) {
            DB::table('scanner_servers')->upsert(['server_id' => $server->id, 'busy_since' => now()], ['server_id'], ['busy_since']);

            return;
        }
        if ($open !== null) {
            $open->update(['last_at' => now()]);
        } elseif (now()->parse($since)->lte(now()->subHours((int) Options::get('busy_hours')))) {
            Find::query()->create(['server_id' => $server->id, 'mark' => Find::markOf(null, 'busy'), 'rule' => 'busy', 'level' => 'hint', 'sum' => sha1("busy $server->uuid"), 'state' => 'open', 'first_at' => $since, 'last_at' => now()]);
            Finds::settle(Find::query()->where('server_id', $server->id)->where('rule', 'busy'));
        }
    }
}
