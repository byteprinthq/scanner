<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Scanner\Models\Find;
use Scanner\Models\Look;
use ZipArchive;

/** Keeps what was found: new, still there, or gone. */
final class Finds
{
    /** @return Builder<Find> what this look saw */
    public static function of(Look $look): Builder
    {
        return Find::query()->where('server_id', $look->server_id)->where('look_id', $look->id);
    }

    /**
     * @param  array<array-key, mixed>  $found  as the program tells it
     * @param  list<string>  $off
     */
    public static function fromNode(Look $look, array $found, array $off): void
    {
        $places = [];
        foreach ($found as $one) {
            $clam = ($one['by'] ?? '') === 'clamav';
            $rule = $clam ? 'clamav' : (string) ($one['rule'] ?? '');
            if (in_array($rule, $off, true) || ! in_array($rule, Inspector::RULES, true)) {
                continue;
            }
            // The test text is the same whoever saw it.
            if ($clam && stripos((string) ($one['rule'] ?? ''), 'eicar') !== false) {
                [$rule, $clam] = ['test', false];
            }
            $path = (string) ($one['path'] ?? '?');
            $inside = isset($one['inside']) ? mb_strimwidth(mb_scrub((string) $one['inside']), 0, 500, '...') : null;
            // A word in a file people only read does nothing by itself, whatever the word is. The text for tests harms nobody anywhere.
            // The settings of a miner inside a plugin are not for reading.
            $settings = $rule === 'miner' && $inside !== null && preg_match('/\.(json|conf|ini)$/i', $inside) === 1;
            $calm = $rule === 'test' || ! $clam && ! $settings && Marks::isText($inside ?? $path);
            $level = $calm ? 'hint' : (($one['sure'] ?? false) ? 'sure' : 'likely');
            $key = "$path\0$rule";
            if (! isset($places[$key]) || Hit::LEVELS[$level] > Hit::LEVELS[$places[$key][1]->level]) {
                $places[$key] = [$path, new Hit($rule, $level, $inside, null, $clam ? mb_strimwidth((string) $one['rule'], 0, 190, '...') : null), $places[$key][2] ?? 0];
            }
            $places[$key][2]++;
        }
        foreach ($places as [$path, $hit, $many]) {
            self::note($look, $path, $hit, null, $many);
        }
    }

    public static function note(Look $look, ?string $path, Hit $hit, ?string $sum, int $places = 1): Find
    {
        $mark = Find::markOf($path, $hit->rule);
        $values = ['path' => $path, 'inside' => $hit->inside, 'places' => $places, 'rule' => $hit->rule, 'level' => $hit->level, 'name' => $hit->name, 'look_id' => $look->id, 'last_at' => now()]
            + ($hit->proof !== null ? ['proof' => $hit->proof] : []) + ($sum !== null ? ['sum' => $sum] : []);
        $find = Find::query()->where('server_id', $look->server_id)->where('mark', $mark)->whereIn('state', ['open', 'fine', 'gone'])->latest('id')->first();
        if ($find === null) {
            return Find::query()->create($values + ['server_id' => $look->server_id, 'mark' => $mark, 'state' => 'open', 'first_at' => now()]);
        }
        if ($find->state === 'gone') {
            $values += ['state' => 'open', 'first_at' => now(), 'told_at' => null, 'done_at' => null, 'user_id' => null];
        } elseif (Hit::LEVELS[$hit->level] > Hit::LEVELS[$find->level]) {
            $values += ['told_at' => null];
        }
        $find->update($values);

        return $find;
    }

    /** The words the program saw, shown with what stands around them, and the checksum of the file. */
    public static function proofs(Look $look, string $path, string $file, string $sum): void
    {
        foreach (self::of($look)->where('path', $path)->get() as $find) {
            $bytes = $find->inside === null ? (string) file_get_contents($file, length: 16 * 1024 * 1024) : self::inside($file, $find->inside);
            $find->update(['sum' => $sum, 'proof' => ($bytes === null ? null : Marks::show($find->rule, $bytes)) ?? $find->proof]);
        }
    }

    /** One file in an archive in an archive: `lib/b.jar!x.class`. */
    private static function inside(string $file, string $way): ?string
    {
        $made = [];
        try {
            foreach (explode('!', $way) as $name) {
                $zip = new ZipArchive;
                if ($zip->open($file, ZipArchive::RDONLY) !== true) {
                    return null;
                }
                $size = $zip->statName($name)['size'] ?? null;
                $bytes = $size === null || $size > 32 * 1024 * 1024 ? false : $zip->getFromName($name, $size + 1);
                $zip->close();
                if ($bytes === false) {
                    return null;
                }
                $made[] = $file = (string) tempnam(sys_get_temp_dir(), 'scanner');
                file_put_contents($file, $bytes);
            }

            return $bytes ?? null;
        } finally {
            array_map(unlink(...), $made);
        }
    }

    /** Finds in files that are not there any more. */
    public static function gone(Server $server): void
    {
        $finds = Find::query()->where('server_id', $server->id)->whereIn('state', ['open', 'fine'])->whereNotNull('path')->where('path', '!=', '?');
        $finds->select(['id', 'path'])->chunkById(500, function (Collection $some) use ($server): void {
            $there = DB::table('scanner_files')->where('server_id', $server->id)->whereIn('mark', $some->map(fn (Find $find): string => md5((string) $find->path)))->pluck('mark')->flip();
            $gone = $some->reject(fn (Find $find): bool => $there->has(md5((string) $find->path)))->modelKeys();
            $gone === [] || Find::query()->whereIn('id', $gone)->update(['state' => 'gone', 'done_at' => now()]);
        });
    }

    /** Rules of which only the program on the node knows. */
    private const array NODE = ['test', 'miner', 'shell', 'web_shell', 'stealer', 'known'];

    /** After everything was read: a find is only gone when a look that is known to work read this file again and saw nothing. What was marked as harmless stays quiet. */
    public static function end(Look $look): void
    {
        $old = Find::query()->where('server_id', $look->server_id)->whereIn('state', ['open', 'fine'])->where(fn ($query) => $query->whereNull('look_id')->orWhere('look_id', '!=', $look->id))->get(['id', 'path', 'rule', 'sum']);
        $files = collect();
        foreach ($old->whereNotNull('path')->map(fn (Find $find): string => md5((string) $find->path))->unique()->chunk(500) as $some) {
            $files = $files->merge(DB::table('scanner_files')->where('server_id', $look->server_id)->whereIn('mark', $some->values())->get(['mark', 'look_id', 'part', 'sha1'])->keyBy('mark'));
        }
        $gone = $old->filter(fn (Find $find): bool => self::isGone($look, $find, $find->path === null ? null : $files->get(md5($find->path))))->modelKeys();
        Find::query()->whereIn('id', $gone)->update(['state' => 'gone', 'done_at' => now()]);
        self::settle(self::of($look));
    }

    /** @param object{look_id: int, part: int, sha1: string|null}|null $file */
    public static function isGone(Look $look, Find $find, ?object $file): bool
    {
        // The use of the server has eyes of its own.
        if ($find->rule === 'busy') {
            return false;
        }
        if ($find->path === null) {
            return true;
        }
        // A hidden name is only seen again when everything is read.
        if ($find->path === '?') {
            return $find->rule !== 'clamav' && $look->whole && $look->proven;
        }
        // Every file is compared with the lists each time, also those that were not read again. Without a checksum there was nothing to compare.
        if ($find->rule === 'list') {
            return $file?->sha1 !== null;
        }
        if ($file === null || (int) $file->look_id !== $look->id || $file->part) {
            return false;
        }

        return match (true) {
            // Nothing proves that ClamAV works. So its word only falls with the file itself.
            $find->rule === 'clamav' => $look->clamav && $look->proven && $file->sha1 !== null && $find->sum !== null && $file->sha1 !== $find->sum,
            in_array($find->rule, self::NODE, true) => $look->proven,
            default => $file->sha1 !== null,
        };
    }

    /** Puts the marks "harmless" on finds, and takes them off when the file is another one now. @param Builder<Find> $finds */
    public static function settle(Builder $finds): void
    {
        foreach ($finds->whereIn('state', ['open', 'fine'])->get() as $find) {
            $fine = $find->sum !== null && DB::table('scanner_fine')->where('sum', $find->sum)->where('rule', $find->rule)
                ->where(fn ($query) => $query->whereNull('server_id')->orWhere('server_id', $find->server_id))->exists();
            if ($fine !== ($find->state === 'fine')) {
                $find->update($fine ? ['state' => 'fine', 'done_at' => now()] : ['state' => 'open', 'done_at' => null, 'user_id' => null, 'told_at' => null]);
            }
        }
    }

    /** Folders from which games load what lies in them. */
    private const string LOADED = '~^(?:plugins/(?:update/)?|mods/(?:[\w.-]+/)?|(?:oxide|carbon|BepInEx)/plugins/(?:[\w.-]+/)?)[^/]+\.(?:jar|cs|dll|so)$~i';

    /** Whether the game runs this file: a plugin, a mod or the program of the server itself. Any other file is only text to it. */
    public static function isLoaded(Server $server, string $path): bool
    {
        if (preg_match(self::LOADED, $path) === 1) {
            return true;
        }
        $command = preg_replace_callback('/\{\{\s*(?:server\.build\.env\.|env\.)?(\w+)\s*\}\}/', fn (array $one): string => (string) ($server->variables->firstWhere('env_variable', $one[1])?->server_value ?? ''), (string) $server->startup);

        return preg_match('~(?:^|[\s"\'=;&|]|\./)'.preg_quote($path, '~').'(?:$|[\s"\';&|])~', (string) $command) === 1;
    }

    /** Only when the owner of the panel switched it on, and only for something new that is sure and that the game loads. */
    public static function stopServer(Look $look, Server $server): void
    {
        if (! Options::get('stop')) {
            return;
        }
        $find = self::of($look)->where('state', 'open')->where('level', 'sure')->where('rule', '!=', 'test')->whereNotNull('path')->where('first_at', '>=', $look->started_at)->get()
            ->first(fn (Find $one): bool => self::isLoaded($server, (string) $one->path));
        if ($find === null || (string) (Daemon::server($server)->details()['state'] ?? 'offline') === 'offline') {
            return;
        }
        Daemon::server($server)->power('stop');
        Activity::event('server:scanner.stop')->subject($server)->property('file', (string) $find->path)->log();
    }
}
