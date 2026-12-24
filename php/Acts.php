<?php

declare(strict_types=1);

namespace Scanner;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use ReflectionMethod;
use Scanner\Models\Find;

/** What a person decides about a find. Rights are checked before. */
final class Acts
{
    /** Takes the file out of the server. It can be brought back until somebody deletes it. */
    public static function away(Server $server, Find $find, User $user): void
    {
        self::alone($server, function () use ($server, $find, $user): void {
            self::must($find, ['open', 'fine'], $find->isFile());
            $path = (string) $find->path;
            // Two finds in one file are one file.
            $all = Find::query()->where('server_id', $server->id)->where('path', $path)->whereIn('state', ['open', 'fine'])->get();
            $program = Program::of($server);
            // The program compares in the same moment. When it or its extension is older than 1.1.0 it cannot, so the panel does it right before and right after.
            $knows = $program->can('scan_expect') && (new ReflectionMethod($program, 'moveAway'))->getNumberOfParameters() > 1;
            $then = $knows && $find->sum !== null ? ['sha1' => $find->sum] : self::unchanged($server, $find);
            try {
                $moved = $program->moveAway([$path], $knows ? [$path => $then] : []);
            } catch (Trouble $trouble) {
                throw in_array($trouble->reason, ['changed', 'not_found'], true) ? new Refused('changed', 409) : $trouble;
            }
            // Exchanged in the moment between: it goes back untouched.
            if (! $knows && ((int) $moved[0]['size'] !== $then['size'] || (int) ($moved[0]['modified'] ?? $then['modified']) !== $then['modified'])) {
                $program->bringBack($moved[0]['id']);
                throw new Refused('changed', 409);
            }
            Find::query()->whereIn('id', $all->modelKeys())->update(['state' => 'away', 'away_id' => $moved[0]['id'], 'user_id' => $user->id, 'done_at' => now()]);
            DB::table('scanner_files')->where('server_id', $server->id)->where('mark', md5((string) $find->path))->delete();
            self::log($server, 'away', $find);
        });
    }

    /**
     * Only the file that was checked is moved, not what took its place since.
     *
     * @return array{size: int, modified: int}
     */
    private static function unchanged(Server $server, Find $find): array
    {
        $files = new Files($server, Files::ACTION);
        $path = (string) $find->path;
        $now = $files->about($path) ?? throw new Refused('changed', 409);
        $place = (string) tempnam(sys_get_temp_dir(), 'scanner');
        try {
            if ($find->sum !== null && $files->copy($path, $place) === true) {
                return hash_file('sha1', $place) === $find->sum ? $now : throw new Refused('changed', 409);
            }
        } finally {
            @unlink($place);
        }
        // Too large or too slow for a checksum here: then its size and time have to be those of the check.
        $then = DB::table('scanner_files')->where('server_id', $server->id)->where('mark', md5($path))->first(['size', 'modified']);

        return $then !== null && (int) $then->size === $now['size'] && (int) $then->modified === $now['modified'] ? $now : throw new Refused('changed', 409);
    }

    /** The file returns, and is checked again right away. */
    public static function back(Server $server, Find $find, ?User $user = null): void
    {
        self::alone($server, function () use ($server, $find, $user): void {
            $all = self::together($server, $find);
            Program::of($server)->bringBack((string) $find->away_id);
            Find::query()->whereIn('id', $all->modelKeys())->update(['state' => 'open', 'away_id' => null, 'user_id' => null, 'done_at' => null, 'told_at' => now()]);
            // What came to its place meanwhile and went again.
            Find::query()->where('server_id', $server->id)->whereIn('mark', $all->pluck('mark'))->where('state', 'gone')->delete();
            Finds::settle(Find::query()->whereIn('id', $all->modelKeys()));
            self::log($server, 'back', $find);
            Plan::can($server) && Plan::ask($server, 'change', false, $user);
        });
    }

    public static function delete(Server $server, Find $find, User $user): void
    {
        self::alone($server, function () use ($server, $find, $user): void {
            $all = self::together($server, $find);
            Program::of($server)->deleteAway((string) $find->away_id);
            Find::query()->whereIn('id', $all->modelKeys())->update(['state' => 'deleted', 'user_id' => $user->id, 'done_at' => now()]);
            self::log($server, 'delete', $find);
        });
    }

    /** Harmless on this server, or everywhere. It counts for exactly this file: a changed one is reported again. */
    public static function fine(Server $server, Find $find, User $user, bool $everywhere): void
    {
        self::must($find, ['open'], $find->sum !== null);
        if ($everywhere && ! $find->isFile()) {
            throw new Refused('state', 409);
        }
        DB::table('scanner_fine')->insertOrIgnore(['server_id' => $everywhere ? null : $server->id, 'place' => $everywhere ? 0 : $server->id, 'sum' => $find->sum, 'rule' => $find->rule, 'path' => $find->path, 'user_id' => $user->id, 'created_at' => now()]);
        $same = Find::query()->where('sum', $find->sum)->where('rule', $find->rule)->where('state', 'open')->when(! $everywhere, fn ($query) => $query->where('server_id', $server->id));
        $same->update(['state' => 'fine', 'user_id' => $user->id, 'done_at' => now()]);
        self::log($server, 'fine', $find);
    }

    public static function notFine(Server $server, Find $find, bool $owner): void
    {
        self::must($find, ['fine'], true);
        $marks = DB::table('scanner_fine')->where('sum', $find->sum)->where('rule', $find->rule);
        if (! $owner && $marks->clone()->whereNull('server_id')->exists()) {
            throw new Refused('everywhere', 409);
        }
        $marks->where(fn ($query) => $query->where('server_id', $server->id)->when($owner, fn ($query) => $query->orWhereNull('server_id')))->delete();
        Finds::settle(Find::query()->where('sum', $find->sum)->where('rule', $find->rule));
        self::log($server, 'not_fine', $find);
    }

    /** @return Collection<int, Find> everything that was found in the file that was put aside */
    private static function together(Server $server, Find $find): Collection
    {
        self::must($find, ['away'], $find->away_id !== null);

        return Find::query()->where('server_id', $server->id)->where('away_id', $find->away_id)->where('state', 'away')->get();
    }

    /** @param list<string> $states */
    private static function must(Find $find, array $states, bool $also): void
    {
        $find->refresh();
        if (! in_array($find->state, $states, true) || ! $also) {
            throw new Refused('state', 409);
        }
    }

    private static function alone(Server $server, Closure $work): void
    {
        $lock = Cache::lock("scanner:act:$server->id", 60);
        if (! $lock->get()) {
            throw new Refused('busy', 409);
        }
        try {
            $work();
        } finally {
            $lock->release();
        }
    }

    private static function log(Server $server, string $what, Find $find): void
    {
        Activity::event("server:scanner.$what")->subject($server)->property('file', $find->path ?? $find->rule)->log();
    }
}
