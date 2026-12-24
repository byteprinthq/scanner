<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Scanner\Models\Find;
use Scanner\Models\Look;
use Throwable;

/**
 * One look, step by step: list the files, let the program on the node read what is new, read closely what can be run, and end.
 * Each step is short and puts itself into the queue again, so that others get their turn.
 */
final class Work
{
    /** Seconds one turn may take. The queue ends a job after 60. */
    private const int TURN = 30;

    /** Turns without success before a look is given up. */
    private const int TRIES = 20;

    /** Files that call themselves text or pictures, of which the first signs are looked at in one look. */
    private const int HEADS = 300;

    public function __construct(private readonly int $look) {}

    public static function later(Look $look, int $seconds = 0): void
    {
        Later::run(self::class, 'go', [$look->id], $seconds);
    }

    public static function go(int $look): void
    {
        (new self($look))->handle();
    }

    public function handle(): void
    {
        $lock = Cache::lock("scanner:work:$this->look", 75);
        if (! $lock->get()) {
            return;
        }
        $look = null;
        try {
            Options::fresh();
            $look = Look::query()->with('server.node', 'server.egg')->find($this->look);
            if ($look === null || $look->status !== 'running' || $look->server === null) {
                return;
            }
            $look->update(['touched_at' => now()]);
            if ($look->server->status !== null || $look->server->transfer !== null) {
                throw new Trouble('moved');
            }
            $wait = match ($look->step) {
                'listing' => $this->list($look, $look->server),
                'scanning' => $this->scan($look, $look->server),
                'reading' => $this->read($look, $look->server),
                default => $this->end($look, $look->server),
            };
            if ($wait !== null) {
                self::later($look, $wait);
            }
        } catch (Throwable $problem) {
            // Scanner was removed while it ran: nobody waits for the result.
            Schema::hasTable('scanner_looks') && $this->failed($problem, $look);
        } finally {
            $lock->release();
        }
    }

    private function failed(Throwable $problem, ?Look $look): void
    {
        if ($look === null || $look->status !== 'running') {
            return;
        }
        $code = match (true) {
            $problem instanceof Trouble => $problem->reason,
            $problem instanceof DaemonConnectionException => 'wings',
            default => 'failed',
        };
        $passes = in_array($code, ['busy', 'silent', 'updating', 'wings', 'failed'], true);
        if ($code === 'failed') {
            report($problem);
        }
        if ($passes && $look->tries < ($code === 'failed' ? 2 : self::TRIES)) {
            $look->update(['tries' => $look->tries + 1, 'touched_at' => now()]);
            self::later($look, 20);

            return;
        }
        $look->update(['status' => 'failed', 'problem' => $code, 'ended_at' => now()]);
        Proof::remove($look);
        DB::table('scanner_files')->where('look_id', $look->id)->where('open', true)->update(['open' => false, 'rules' => '']);
        Plan::next($look->node_id);
    }

    private function list(Look $look, Server $server): int
    {
        $files = new Files($server);
        $rules = Options::rules();
        Proof::put($look, $server);
        $all = $files->all();
        $proof = Proof::name($look);
        $sees = false;
        $seen = $some = $old = [];
        foreach ($all as $file) {
            if ($file['path'] === $proof) {
                $sees = true;

                continue;
            }
            if (Proof::isOld($look, $file['path'])) {
                $old[] = $file['path'];

                continue;
            }
            $mark = md5($file['path']);
            if (! isset($seen[$raw = hex2bin($mark)])) {
                $seen[$raw] = true;
                $some[$mark] = $file;
            }
            if (count($some) === 500) {
                $this->fresh($look, $some, $rules);
                $some = [];
            }
        }
        $this->fresh($look, $some, $rules);
        $complete = $all->getReturn();
        $old === [] || rescue(fn () => Daemon::server($server)->files()->deleteFiles('/', $old), null, false);
        // A list without our own archive is no list, so nothing on it is missing either.
        throw_if($complete && ! $sees, new Trouble('blind'));
        // What is not on a complete list is gone.
        if ($complete) {
            DB::table('scanner_files')->where('server_id', $server->id)->select(['id', 'mark'])->chunkById(1000, function (Collection $old) use ($seen): void {
                $gone = $old->reject(fn (object $one): bool => isset($seen[hex2bin($one->mark)]))->pluck('id');
                $gone->isEmpty() || DB::table('scanner_files')->whereIn('id', $gone)->delete();
            });
            Finds::gone($server);
        }
        $total = $this->open($look)->count();
        $look->update(['step' => 'scanning', 'proven' => false, 'total' => $total, 'files' => count($seen), 'early' => ! $complete, 'tries' => 0]);

        return 0;
    }

    /** Writes down which of these files are new or changed. In small steps: other extensions wait for the same database. @param array<string, array{path: string, size: int, modified: int}> $files */
    private function fresh(Look $look, array $files, string $rules): void
    {
        $known = $files === [] ? collect() : DB::table('scanner_files')->where('server_id', $look->server_id)->whereIn('mark', array_keys($files))->get(['mark', 'size', 'modified', 'rules', 'look_id'])->keyBy('mark');
        $fresh = [];
        foreach ($files as $mark => $file) {
            $old = $known->get($mark);
            // Begun a second time, this look has some of them already.
            $mine = $old !== null && (int) $old->look_id === $look->id;
            if ($look->whole && ! $mine || $old === null || (int) $old->size !== $file['size'] || (int) $old->modified !== $file['modified'] || $old->rules !== $rules) {
                $fresh[] = ['server_id' => $look->server_id, 'mark' => $mark, ...$file, 'rules' => $rules, 'md5' => null, 'sha1' => null, 'sha256' => null, 'look_id' => $look->id, 'open' => true, 'part' => false];
            }
        }
        $fresh === [] || DB::table('scanner_files')->upsert($fresh, ['server_id', 'mark'], ['path', 'size', 'modified', 'rules', 'md5', 'sha1', 'sha256', 'look_id', 'open', 'part']);
    }

    private function scan(Look $look, Server $server): int
    {
        $program = Program::of($server);
        if ($look->job === null) {
            $paths = $this->open($look)->orderBy('id')->limit(1000)->pluck('path')->all();
            // Without a list of single files it reads all but what is never run.
            $except = ($look->whole ? null : Files::only([...$paths, Proof::name($look)])) ?? Files::LEFT;
            $look->update(['job' => $program->scan('', $except), 'tries' => 0]);

            return 2;
        }
        try {
            $state = $program->job($look->job);
        } catch (Trouble $trouble) {
            if ($trouble->reason !== 'not_found') {
                throw $trouble;
            }
            $state = ['status' => 'interrupted'];
        }
        if ($state['status'] === 'interrupted') {
            // The program or the machine was started again. The same work begins once more.
            $look->update(['job' => null, 'tries' => $look->tries + 1]);
            throw_if($look->tries > 5, new Trouble('interrupted'));

            return 5;
        }
        if (in_array($state['status'], ['waiting', 'running'], true)) {
            $look->update(['done' => (int) ($state['files'] ?? 0)]);

            return $look->created_at->diffInMinutes(now()) < 2 ? 2 : 6;
        }
        if ($state['status'] !== 'done') {
            throw isset($state['problem']) ? Trouble::from($state['problem']) : new Trouble('stopped');
        }
        $result = $state['result'];
        $leftOut = (int) ($result['left_out'] ?? 0);
        [$sees, $found] = Proof::check($look, (array) ($result['found'] ?? []), (string) ($program->info()['version'] ?? ''));
        // What it did see is worth telling in any case.
        Finds::fromNode($look, $found, Options::off());
        $stopped = (bool) ($result['early'] ?? false);
        // It stops after a thousand finds, perhaps before it came to ours. Then nothing is called gone.
        throw_if(! $sees && ! $stopped, new Trouble('blind'));
        $unread = Proof::tooLarge($look, $program, $leftOut);
        Proof::remove($look);
        $look->update(['step' => 'reading', 'proven' => $sees && ! $stopped && ! $unread, 'done' => 0, 'total' => $this->open($look)->count(), 'left_out' => $leftOut, 'clamav' => (bool) ($result['clamav'] ?? false), 'early' => $look->early || $stopped, 'tries' => 0]);

        return 0;
    }

    private function read(Look $look, Server $server): int
    {
        $until = microtime(true) + self::TURN;
        $files = new Files($server);
        $inspector = new Inspector(Options::off(), Options::own());
        $java = self::isJava($server);
        // Also files with an older find: nothing is called gone that was not looked at again.
        $found = Find::query()->where('server_id', $server->id)->whereIn('state', ['open', 'fine'])->whereNotNull('path')->pluck('path')->flip();
        $close = function (array $ids): void {
            DB::table('scanner_files')->whereIn('id', $ids)->update(['open' => false]);
        };
        $counter = "scanner:heads:$look->id";
        while (true) {
            $some = $this->open($look)->orderBy('id')->limit(200)->get(['id', 'path', 'size']);
            if ($some->isEmpty()) {
                $look->update(['step' => 'ending', 'done' => $look->total]);

                return 0;
            }
            foreach ($some as $file) {
                if (microtime(true) > $until) {
                    $look->update(['done' => max(0, $look->total - $this->open($look)->count()), 'tries' => 0]);

                    return 0;
                }
                if (Files::reads($file->path) || $found->has($file->path) || $inspector->wants($file->path)) {
                    // Closed first: a file that ends the whole turn is not tried for ever.
                    $close([$file->id]);
                    $this->one($look, $files, $inspector, $file, $java);
                } elseif ($file->size > 20_000 && Inspector::couldHide($file->path) && (int) Cache::get($counter, 0) < self::HEADS) {
                    Cache::put($counter, (int) Cache::get($counter, 0) + 1, 3600);
                    if (Inspector::program($files->head($file->path)) !== null) {
                        $this->one($look, $files, $inspector, $file, $java);
                    }
                    $close([$file->id]);
                } else {
                    $close([$file->id]);
                }
            }
        }
    }

    private function one(Look $look, Files $files, Inspector $inspector, object $file, bool $java): void
    {
        $part = function () use ($look, $file): void {
            DB::table('scanner_files')->where('id', $file->id)->update(['part' => true]);
            $look->increment('left_out');
        };
        if ($file->size > Files::LARGEST) {
            $part();

            return;
        }
        $place = (string) tempnam(sys_get_temp_dir(), 'scanner');
        try {
            $copied = $files->copy($file->path, $place);
            if ($copied !== true) {
                $copied === null && $part();

                return;
            }
            $sums = ['md5' => hash_file('md5', $place), 'sha1' => hash_file('sha1', $place), 'sha256' => hash_file('sha256', $place)];
            DB::table('scanner_files')->where('id', $file->id)->update($sums);
            Finds::proofs($look, $file->path, $place, $sums['sha1']);
            foreach ($inspector->look($place, $file->path, $java) as $hit) {
                Finds::note($look, $file->path, $hit, $sums['sha1']);
            }
            if ($inspector->cut) {
                $part();
            }
        } finally {
            @unlink($place);
        }
    }

    private function end(Look $look, Server $server): null
    {
        $off = Options::off();
        in_array('list', $off, true) || Lists::compare($look);
        if (! in_array('start', $off, true)) {
            StartCommand::look($look, $server);
        }
        Finds::end($look);
        if (Options::get('modrinth')) {
            rescue(fn () => Modrinth::name($look));
        }
        $fresh = Finds::of($look)->where('state', 'open')->where('first_at', '>=', $look->started_at)->count();
        $look->update(['status' => 'done', 'fresh' => $fresh, 'ended_at' => now(), 'done' => $look->total]);
        DB::table('scanner_servers')->upsert(['server_id' => $server->id, 'checked_at' => now()] + ($look->whole ? ['whole_at' => now()] : []), ['server_id'], ['checked_at', ...($look->whole ? ['whole_at'] : [])]);
        Finds::stopServer($look, $server);
        Plan::next($look->node_id);

        return null;
    }

    private function open(Look $look): \Illuminate\Database\Query\Builder
    {
        return DB::table('scanner_files')->where('look_id', $look->id)->where('open', true);
    }

    /** Minecraft and its like: the game is a jar, other programs have no place there. */
    public static function isJava(Server $server): bool
    {
        return in_array('eula', (array) $server->egg?->inherit_features, true) || preg_match('/\bjava\b/i', $server->startup.' '.$server->image) === 1;
    }
}
