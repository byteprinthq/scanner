<?php

declare(strict_types=1);

namespace Scanner;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Node\Link;
use Node\Program;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Scanner\Models\Find;
use Scanner\Models\Look;

/** When which server is looked at. */
final class Plan
{
    /** Minutes after a change until the look: somebody who uploads ten files gets one look, not ten. */
    private const int CALM = 2;

    /** Events that put files on a server or change them. */
    private const array CHANGES = ['server:file.write', 'server:file.uploaded', 'server:file.pull', 'server:file.decompress', 'server:file.rename', 'server:file.copy', 'server:sftp.write', 'server:sftp.create',
        'server:sftp.rename', 'server:backup.restore-complete', 'server:startup.edit', 'server:startup.image', 'market:install', 'market:update', 'market:pack', 'market:setup', 'market:undo', 'market:older', 'files:restore', 'trash:restore',
        'server:importer.done', 'backups-plus:restored', 'server:rusttools.plugin_installed', 'server:rusttools.plugin_updated'];

    /** Asks for a look. One that is open already is returned instead; a button may make it reach further. */
    public static function ask(Server $server, string $why, bool $whole, ?User $user = null): Look
    {
        return Cache::lock("scanner:ask:$server->id", 10)->block(5, function () use ($server, $why, $whole, $user): Look {
            $open = Look::query()->where('server_id', $server->id)->whereIn('status', Look::OPEN)->first();
            if ($open !== null) {
                if ($open->status === 'waiting' && ($whole && ! $open->whole || $why === 'button')) {
                    $open->update(['whole' => $open->whole || $whole, 'why' => $why, 'user_id' => $user?->id ?? $open->user_id]);
                }
            } else {
                $open = Look::query()->create(['server_id' => $server->id, 'node_id' => $server->node_id, 'user_id' => $user?->id, 'why' => $why, 'whole' => $whole || self::never($server), 'status' => 'waiting', 'step' => 'listing', 'created_at' => now()]);
            }
            self::due($server->id, null, null);
            self::next($server->node_id);

            return $open->refresh();
        });
    }

    private static function never(Server $server): bool
    {
        return ! DB::table('scanner_servers')->where('server_id', $server->id)->whereNotNull('whole_at')->exists();
    }

    private static function due(int $server, ?CarbonImmutable $at, ?string $why): void
    {
        DB::table('scanner_servers')->upsert(['server_id' => $server, 'due_at' => $at, 'due_why' => $why], ['server_id'], ['due_at', 'due_why']);
    }

    /** Starts waiting looks of a node while there is room. People who wait come before the plan. */
    public static function next(int $node): void
    {
        $lock = Cache::lock("scanner:next:$node", 10);
        if (! $lock->get()) {
            return;
        }
        try {
            $free = (int) Options::get('at_once') - Look::query()->where('node_id', $node)->where('status', 'running')->count();
            foreach ($free > 0 ? Look::query()->where('node_id', $node)->where('status', 'waiting')->orderByRaw("case why when 'button' then 0 when 'install' then 1 when 'change' then 2 else 3 end")->orderBy('id')->limit($free)->get() : [] as $look) {
                $look->update(['status' => 'running', 'started_at' => now(), 'touched_at' => now()]);
                Work::later($look);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Asked before anything runs: without the program on a node nothing can be looked at, so there is nothing to do. Looks that are
     * still open are brought to an end all the same.
     */
    public static function waits(): bool
    {
        return (bool) rescue(function (): bool {
            if (Node::query()->get()->contains(fn (Node $node): bool => (new Link($node))->isMade()) || Look::query()->whereIn('status', Look::OPEN)->exists()) {
                return true;
            }
            // What changes meanwhile is not looked at later, as before: there was no program for it then.
            Cache::forget('scanner:read');

            return false;
        }, false);
    }

    /** Whether there is a history that could get old. */
    public static function keeps(): bool
    {
        return (bool) rescue(fn (): bool => Look::query()->exists() || Find::query()->exists(), false);
    }

    /** Every minute, in the queue. After $until no further node is asked: what is left waits for the next minute. */
    public static function tick(?float $until = null): void
    {
        $until ??= INF;
        Options::fresh();
        rescue(self::changes(...));
        rescue(fn () => self::start($until));
        rescue(fn () => self::night($until));
        // A worker that was stopped in the middle left these behind.
        rescue(fn () => self::stale($until));
        foreach (Look::query()->where('status', 'waiting')->distinct()->pluck('node_id') as $node) {
            // A server that moved to another node meanwhile is looked at there.
            rescue(fn () => self::next((int) $node));
        }
        rescue(Tell::people(...));
    }

    /** A worker that was stopped in the middle left these behind. */
    private static function stale(float $until = INF): void
    {
        Look::query()->where('status', 'running')->where('touched_at', '<', now()->subMinutes(5))->each(function (Look $look) use ($until): void {
            rescue(function () use ($look, $until): void {
                // Giving one up asks its node. Later, when there is no time left or the node does not answer.
                if ($look->tries >= 5 && (microtime(true) > $until || Round::leftOut($look->node_id))) {
                    return;
                }
                $look->update(['touched_at' => now(), 'tries' => $look->tries + 1]);
                if ($look->tries <= 5) {
                    Work::later($look);

                    return;
                }
                $look->update(['status' => 'failed', 'problem' => 'failed', 'ended_at' => now()]);
                Proof::remove($look);
            });
        });
    }

    /** Files that were changed through the panel, over SFTP or by another extension: all of them write it down. */
    private static function changes(): void
    {
        $last = (int) (DB::table('activity_logs')->max('id') ?? 0);
        $from = (int) Cache::get('scanner:read', $last);
        Cache::forever('scanner:read', $last);
        if (! Options::get('changes') || $from >= $last) {
            return;
        }
        $servers = DB::table('activity_log_subjects')->join('activity_logs', 'activity_logs.id', '=', 'activity_log_id')->whereBetween('activity_logs.id', [$from + 1, $last])
            ->where('subject_type', 'server')->whereIn('event', self::CHANGES)->distinct()->pluck('subject_id');
        foreach ($servers as $id) {
            if (Server::query()->whereKey($id)->exists()) {
                self::due((int) $id, now()->toImmutable()->addMinutes(self::CALM), 'change');
            }
        }
    }

    public static function installed(string $uuid): void
    {
        $server = Server::query()->where('uuid', $uuid)->first();
        if ($server !== null && Options::get('changes')) {
            self::due($server->id, now()->toImmutable()->addMinute(), 'install');
        }
    }

    private static function start(float $until = INF): void
    {
        // Servers of a node that does not answer keep their wish, and do not stand in the way of the others.
        $silent = Node::query()->pluck('id')->filter(fn (int $node): bool => Round::leftOut($node));
        $due = DB::table('scanner_servers')->where('due_at', '<=', now())->when($silent->isNotEmpty(), fn ($query) => $query->whereNotIn('server_id', Server::query()->whereIn('node_id', $silent)->select('id')));
        foreach ($due->orderBy('due_at')->limit(200)->get() as $one) {
            if (microtime(true) > $until) {
                return;
            }
            $server = Server::query()->with('node')->find($one->server_id);
            // Closed by the extension Plans: nothing new starts, and the wish is forgotten.
            if ($server !== null && ! Allowed::open($server)) {
                self::due((int) $one->server_id, null, null);

                continue;
            }
            $why = $server === null || Round::leftOut($server->node_id) ? null : self::whyNot($server);
            if ($server !== null && (Round::leftOut($server->node_id) || $why === 'silent')) {
                continue;
            }
            if ($server === null || $why !== null || Look::query()->where('server_id', $one->server_id)->where('status', 'running')->exists()) {
                // Busy now: right after this look the changes since are looked at.
                $why !== null && self::due((int) $one->server_id, null, null);

                continue;
            }
            self::ask($server, $one->due_why ?? 'change', false);
        }
    }

    public static function can(Server $server): bool
    {
        return self::whyNot($server) === null;
    }

    /** May ask the node, and remembers one that does not answer. */
    private static function whyNot(Server $server): ?string
    {
        if ($server->status !== null || $server->transfer !== null) {
            return 'server';
        }
        $why = Program::of($server)->whyNot('scan');
        if ($why === 'silent') {
            Round::leaveOut($server->node_id);
        }

        return $why;
    }

    public static function isNight(CarbonImmutable $now): bool
    {
        [$from, $until] = [(int) Options::get('night_from'), (int) Options::get('night_until')];

        return $from <= $until ? $now->hour >= $from && $now->hour < $until : $now->hour >= $from || $now->hour < $until;
    }

    /** One server for each free place on a node, the one that waited longest first. */
    private static function night(float $until = INF): void
    {
        if (! Options::get('night') || ! self::isNight(now()->toImmutable())) {
            return;
        }
        $busy = Look::query()->whereIn('status', Look::OPEN)->selectRaw('node_id, count(*) as many')->groupBy('node_id')->pluck('many', 'node_id');
        // Tried tonight already, also when it failed.
        $tried = Look::query()->where('created_at', '>', now()->subHours(20))->whereIn('why', ['night'])->pluck('server_id');
        $all = Server::query()->with('node')->leftJoin('scanner_servers', 'scanner_servers.server_id', '=', 'servers.id')->whereNull('servers.status')->whereNotIn('servers.id', $tried)
            ->where(fn ($query) => $query->whereNull('checked_at')->orWhere('checked_at', '<', now()->subHours(20)))->orderBy('checked_at')->orderBy('servers.id')->limit(2000)->get(['servers.*', 'whole_at']);
        /** @var Collection<int, Server> $servers */
        foreach ($all->groupBy('node_id') as $node => $servers) {
            $free = (int) Options::get('at_once') - (int) ($busy[$node] ?? 0);
            foreach ($servers as $server) {
                if ($free < 1 || Round::leftOut((int) $node)) {
                    break;
                }
                if (microtime(true) > $until) {
                    return;
                }
                if (Allowed::open($server) && self::can($server)) {
                    $whole = $server->whole_at === null || CarbonImmutable::parse($server->whole_at)->lt(now()->subDays((int) Options::get('whole_days')));
                    self::ask($server, 'night', $whole);
                    $free--;
                }
            }
        }
    }

    /** Once a day: what nobody needs any more. */
    public static function tidy(): void
    {
        Options::fresh();
        $old = now()->subDays((int) Options::get('keep_days'));
        Look::query()->whereNotIn('status', Look::OPEN)->where('ended_at', '<', $old)->delete();
        Find::query()->whereIn('state', ['gone', 'deleted'])->where('done_at', '<', $old)->delete();
    }
}
