<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Support\Facades\DB;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Scanner\Models\Look;
use Throwable;
use ZipArchive;

/**
 * Whether the program on the node still sees. A program that went blind answers "nothing found" like one that looked, so in every look it also gets a small
 * archive of ours: one short text for each word it knows, each only a piece that does nothing. It has to name all of them.
 */
final class Proof
{
    private const string NAME = '.scanner-check-';

    /** The words below are those of every program before this version. Raise it with each version of Node whose words were compared (daemon/src/scan.rs). */
    private const string KNOWN_BEFORE = '1.4.0';

    /** As in the program: a rule wants to see one word of each group. */
    private const array RULES = [
        ['test', ['EICAR-STANDARD-'.'ANTIVIRUS-TEST-FILE']],
        ['miner', ['stratum+tcp://', 'stratum+ssl://', 'stratum1+tcp://', 'stratum2+tcp://']],
        ['miner', ['xmrig', 'XMRig'], ['donate-level', 'randomx', 'RandomX', 'cryptonight']],
        ['known', ['85.217.144.130', 'files-8ie.pages.dev', 'dev/neko/nekoclient', 'files.skyrage.de', 'connect.skyrage.de']],
        ['shell', ['bash -i >& /dev/tcp/', 'sh -i >& /dev/tcp/', 'nc -e /bin/', 'ncat -e /bin/', 'bash -i 5<> /dev/tcp/']],
        ['shell', ['/dev/tcp/'], ['exec 5<>', '0>&1', '<&5']],
        ['shell', ['pty.spawn('], ['socket.socket('], ['os.dup2(']],
        ['web_shell', ['<?php', '<?='], ['eval(base64_decode(', 'eval(gzinflate(', 'eval(str_rot13(', 'assert($_POST', 'assert($_REQUEST', 'eval($_POST', 'eval($_GET', 'eval($_REQUEST', 'system($_GET', 'system($_POST',
            'system($_REQUEST', 'passthru($_', 'shell_exec($_']],
        ['stealer', ['discord.com/api/webhooks/', 'discordapp.com/api/webhooks/'], ['Local Storage/leveldb', 'Local Storage\\leveldb', '\\Local Storage\\', 'Login Data']],
    ];

    /** The name cannot be guessed, so that nobody else's file is taken for ours. */
    public static function name(Look $look): string
    {
        return self::called((string) $look->server?->uuid, $look->id);
    }

    private static function called(string $server, int $look): string
    {
        return self::NAME.$look.'-'.substr(hash_hmac('sha256', "scanner $server $look", (string) config('app.key')), 0, 16);
    }

    /** One that an earlier look left behind, because its worker was killed. */
    public static function isOld(Look $look, string $path): bool
    {
        return preg_match('/^'.preg_quote(self::NAME, '/').'(\d{1,18})-/', $path, $id) === 1 && (int) $id[1] !== $look->id && hash_equals(self::called((string) $look->server?->uuid, (int) $id[1]), $path);
    }

    /** @return array<string, array{string, string}> rule and text of each file in the archive */
    public static function pieces(): array
    {
        $all = [];
        foreach (self::RULES as $which => $groups) {
            $rule = array_shift($groups);
            for ($at = 0; $at < max(array_map(count(...), $groups)); $at++) {
                $all["$which-$at.txt"] = [$rule, "A test of Scanner. It does nothing.\n".implode("\n", array_map(fn (array $group): string => $group[$at % count($group)], $groups))."\n"];
            }
        }

        return $all;
    }

    public static function archive(): string
    {
        $place = (string) tempnam(sys_get_temp_dir(), 'scanner');
        try {
            $zip = new ZipArchive;
            $zip->open($place, ZipArchive::OVERWRITE);
            foreach (self::pieces() as $name => [, $text]) {
                $zip->addFromString($name, $text);
            }
            $zip->close();

            return (string) file_get_contents($place);
        } finally {
            @unlink($place);
        }
    }

    public static function put(Look $look, Server $server): void
    {
        try {
            Daemon::server($server)->files()->putContent('/'.self::name($look), self::archive());
        } catch (Throwable $problem) {
            // A node that is away is asked again; a full or closed server is told.
            throw_if(($problem instanceof \Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException) && in_array($problem->getStatusCode(), [502, 503, 504], true), $problem);
            report($problem);
            throw new Trouble('no_proof');
        }
    }

    public static function remove(Look $look): void
    {
        $server = $look->server;
        if ($server !== null) {
            rescue(fn () => Daemon::server($server)->files()->deleteFiles('/', [self::name($look)]), null, false);
        }
    }

    /** Everything that runs now, before Scanner is removed. */
    public static function removeAll(): void
    {
        Look::query()->with('server.node')->where('status', 'running')->limit(20)->get()->each(self::remove(...));
    }

    /**
     * @param  array<array-key, mixed>  $found  what the program named
     * @return array{bool, list<array<string, mixed>>} whether it saw all of ours, and what is not ours
     */
    public static function check(Look $look, array $found, string $version): array
    {
        [$name, $pieces, $seen, $rest] = [self::name($look), self::pieces(), [], []];
        foreach ($found as $one) {
            if (($one['path'] ?? null) !== $name) {
                $rest[] = $one;
            } elseif (isset($pieces[$inside = (string) ($one['inside'] ?? '')]) && $pieces[$inside][0] === ($one['rule'] ?? null)) {
                $seen[$inside] = $pieces[$inside][0];
            }
        }
        // A newer program may know other words, but each rule still has to speak.
        $fine = version_compare($version, self::KNOWN_BEFORE, '<') ? count($seen) === count($pieces) : array_diff(array_column($pieces, 0), $seen) === [];

        return [$fine, $rest];
    }

    /** Files the program leaves out for their size: its silence says nothing about them. */
    public static function tooLarge(Look $look, Program $program, int $leftOut): bool
    {
        $large = DB::table('scanner_files')->where('server_id', $look->server_id)->where('size', '>', 1024 * 1024 * (int) ($program->info()['limits']['read_mb'] ?? 32));
        $large->clone()->where('look_id', $look->id)->update(['part' => true]);

        // More than those: which ones is not known.
        return $leftOut > $large->count();
    }
}
