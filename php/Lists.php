<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Scanner\Models\Look;
use Throwable;

/** Checksums of known harmful files. They are compared here, on the panel: none is ever sent anywhere. */
final class Lists
{
    /** So many checksums one list may hold, and so big its download may be. */
    public const int MOST = 300_000;

    /** Lines that are read, also empty ones and comments. */
    private const int LINES = 2_000_000;

    public const int BYTES = 25 * 1024 * 1024;

    /** @return list<array{id: string, name: string, source: string, licence: string, sums: array<string, string>}> the ones that come with the extension */
    public static function ours(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__).'/resources/known/files.json'), true, flags: JSON_THROW_ON_ERROR)['lists'];
    }

    /** Every file of the server that was read, also earlier: a list may have grown since. */
    public static function compare(Look $look): void
    {
        $names = [];
        foreach (self::ours() as $list) {
            foreach ($list['sums'] as $sum => $name) {
                $names[$sum] = "$name, {$list['name']}";
            }
        }
        $files = DB::table('scanner_files')->where('server_id', $look->server_id)->whereNotNull('sha1');
        foreach ($files->clone()->where(fn ($query) => $query->whereIn('sha1', array_keys($names))->orWhereIn('sha256', array_keys($names)))->get() as $file) {
            self::note($look, $file, $names[$file->sha1] ?? $names[$file->sha256]);
        }
        foreach (['md5', 'sha1', 'sha256'] as $kind) {
            foreach ($files->clone()->join('scanner_sums', "scanner_files.$kind", '=', 'scanner_sums.sum')->join('scanner_lists', 'scanner_lists.id', '=', 'scanner_sums.list_id')
                ->where('scanner_lists.on', true)->get(['scanner_files.*', 'scanner_lists.name as list']) as $file) {
                self::note($look, $file, $file->list);
            }
        }
    }

    private static function note(Look $look, object $file, string $name): void
    {
        Finds::note($look, $file->path, new Hit('list', 'sure', null, 'SHA-1 '.$file->sha1, mb_strimwidth($name, 0, 190, '...')), $file->sha1);
    }

    /**
     * MD5, SHA-1 and SHA-256 from a file: the first on each line that is not a comment. Read line by line, a list may be large.
     *
     * @return list<string>
     */
    public static function read(string $path): array
    {
        $file = fopen($path, 'rb') ?: throw new RuntimeException('none');
        $all = [];
        $lines = 0;
        $whole = true;
        try {
            while (($line = fgets($file, 4096)) !== false) {
                $begins = $whole;
                $whole = str_ends_with($line, "\n");
                if (++$lines > self::LINES) {
                    throw new RuntimeException('many');
                }
                if ($begins && ! preg_match('/^\s*(#|\/\/|;)/', $line) && preg_match('/(?<![0-9a-f])([0-9a-f]{64}|[0-9a-f]{40}|[0-9a-f]{32})(?![0-9a-f])/i', $line, $found)) {
                    $all[strtolower($found[1])] = true;
                    if (count($all) > self::MOST) {
                        throw new RuntimeException('many');
                    }
                }
            }
        } finally {
            fclose($file);
        }

        return array_map(strval(...), array_keys($all));
    }

    /** @return list<string> */
    public static function sums(string $text): array
    {
        $place = (string) tempnam(sys_get_temp_dir(), 'scanner');
        try {
            file_put_contents($place, $text);

            return self::read($place);
        } finally {
            @unlink($place);
        }
    }

    /** In small steps, so that nobody waits: the new ones first, then what is on the list no more. @param list<string> $sums */
    public static function fill(int $list, array $sums): void
    {
        foreach (array_chunk($sums, 1000) as $some) {
            DB::table('scanner_sums')->insertOrIgnore(array_map(fn (string $sum): array => ['list_id' => $list, 'sum' => $sum], $some));
        }
        $new = array_fill_keys($sums, true);
        $last = '';
        while (($some = DB::table('scanner_sums')->where('list_id', $list)->where('sum', '>', $last)->orderBy('sum')->limit(1000)->pluck('sum'))->isNotEmpty()) {
            $last = (string) $some->last();
            $gone = $some->reject(fn (string $sum): bool => isset($new[$sum]));
            $gone->isEmpty() || DB::table('scanner_sums')->where('list_id', $list)->whereIn('sum', $gone->values())->delete();
        }
        DB::table('scanner_lists')->where('id', $list)->update(['sums' => count($sums), 'problem' => null, 'read_at' => now(), 'updated_at' => now()]);
    }

    /** Asks the address of a list. What is wrong is kept beside it; the old checksums stay. */
    public static function fetch(int $list): void
    {
        $about = DB::table('scanner_lists')->find($list);
        if ($about === null || $about->address === null) {
            return;
        }
        $place = (string) tempnam(sys_get_temp_dir(), 'scanner');
        try {
            $answer = Outside::to(decrypt($about->address), 40)->withOptions(['sink' => $place, 'progress' => function (int $all, int $got): void {
                throw_if($all > self::BYTES || $got > self::BYTES, new RuntimeException('big'));
            }])->get(decrypt($about->address));
            throw_unless($answer->ok(), new RuntimeException('answer '.$answer->status()));
            $sums = self::read($place);
            throw_if($sums === [], new RuntimeException('none'));
            self::fill($list, $sums);
        } catch (Throwable $problem) {
            $code = preg_match('/^(big|many|none|answer \d+)$/', $problem->getMessage()) ? $problem->getMessage() : 'connection';
            DB::table('scanner_lists')->where('id', $list)->update(['problem' => $code]);
        } finally {
            @unlink($place);
        }
    }

    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => DB::table('scanner_lists')->where('on', true)->whereNotNull('address')->exists(), false);
    }

    /** Once a day. Each address is asked in the queue: one that is slow holds up nothing on the schedule. */
    public static function renew(): void
    {
        foreach (DB::table('scanner_lists')->where('on', true)->whereNotNull('address')->pluck('id') as $id) {
            Round::dispatch('list', (int) $id);
        }
    }
}
