<?php

declare(strict_types=1);

namespace Scanner;

use Carbon\CarbonImmutable;
use Generator;
use Node\Program;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use RuntimeException;

/** The files of one server: their list from the program, their contents from Wings. */
final class Files
{
    /** Worlds, pictures and logs: nothing in them is ever run, and they are most of the bytes. */
    public const array LEFT = ['*.mca', '*.mcc', '*.mcr', '*.dat_old', '*.nbt', '*.schem', '*.schematic', '*.linear', '*.ogg', '*.log.gz', '*.png', '*.jpg', '*.map', '*.sav',
        'playerdata', 'stats', 'advancements', 'region', 'entities', 'poi', 'logs', 'crash-reports', 'node_modules', '.git'];

    /** What can be run. When there are more files than one list holds, these come first. */
    private const string RUNS = '\.(jar|zip|class|sh|bash|zsh|py|js|php|ps1|bat|cmd|exe|so|dll|elf|bin)$|^[^.]+$|^\.[^.]+$';

    /** Bigger files are read by the program on the node only. */
    public const int LARGEST = 64 * 1024 * 1024;

    /** Seconds for the copy of one file. The page waits 20 for an answer, so an action has less. */
    public const int SECONDS = 25;

    public const int ACTION = 8;

    public function __construct(private readonly Server $server, private readonly int $seconds = self::SECONDS) {}

    /** @return Generator<int, array{path: string, size: int, modified: int}, mixed, bool> returns whether the list is complete */
    public function all(): Generator
    {
        $program = Program::of($this->server);
        $complete = true;
        foreach ([self::RUNS, '.'] as $names) {
            $hits = $program->search(['text' => $names, 'pattern' => true, 'look_in' => 'names', 'except' => self::LEFT, 'hits' => 5000, 'per_file' => 1, 'seconds' => 20]);
            foreach ($hits as $hit) {
                if (! ($hit['folder'] ?? false) && ($hit['size'] ?? 0) > 0) {
                    yield ['path' => (string) $hit['path'], 'size' => (int) $hit['size'], 'modified' => (int) ($hit['modified'] ?? 0)];
                }
            }
            $complete = $complete && ($hits->getReturn()['early'] ?? null) === null;
        }

        return $complete;
    }

    /** Whether reading it closely can say more than the program did. */
    public static function reads(string $path): bool
    {
        return preg_match('~'.self::RUNS.'~i', basename($path)) === 1;
    }

    /** Copies a file to a place on this machine: false when it is gone, null when it is too large or takes too long. A file may still grow, so its size is counted. */
    public function copy(string $path, string $to): ?bool
    {
        $until = microtime(true) + $this->seconds;
        try {
            $answer = $this->ask($path, ['stream' => true]);
        } catch (DaemonConnectionException $problem) {
            return $this->isGone($path, $problem) ? false : throw $problem;
        }
        $body = $answer->toPsrResponse()->getBody();
        $file = fopen($to, 'wb') ?: throw new RuntimeException('No room for a copy.');
        try {
            $size = 0;
            while (! $body->eof()) {
                $piece = $body->read(256 * 1024);
                $size += strlen($piece);
                if ($size > self::LARGEST || microtime(true) > $until) {
                    return null;
                }
                if (fwrite($file, $piece) !== strlen($piece)) {
                    throw new RuntimeException('No room for a copy.');
                }
            }
            $long = $answer->header('Content-Length');
            if ($long !== '' && $size < (int) $long) {
                throw new RuntimeException('The copy of a file ended too early.');
            }

            return true;
        } finally {
            fclose($file);
            $body->close();
        }
    }

    /** The first signs of a file, without the rest. */
    public function head(string $path): string
    {
        try {
            $body = $this->ask($path, ['stream' => true])->toPsrResponse()->getBody();
            $head = $body->read(8);
            $body->close();

            return $head;
        } catch (DaemonConnectionException $problem) {
            return $this->isGone($path, $problem) ? '' : throw $problem;
        }
    }

    /** What the node says about a file now; nothing when it is not there. @return array{size: int, modified: int}|null */
    public function about(string $path): ?array
    {
        try {
            $all = Listing::of($this->server, dirname($path) === '.' ? '' : dirname($path));
        } catch (DaemonConnectionException $problem) {
            // Without its folder it is gone, too.
            return dirname($path) !== '.' && $this->isGone(dirname($path), $problem) ? null : throw $problem;
        }
        foreach ($all as $one) {
            if ($one['name'] === basename($path)) {
                return ['size' => (int) $one['size'], 'modified' => (int) CarbonImmutable::parse($one['modified'])->getTimestamp()];
            }
        }

        return null;
    }

    /** Wings answers 500 for a file that went away meanwhile, as for everything else. So the folder is asked. */
    private function isGone(string $path, DaemonConnectionException $problem): bool
    {
        return match (true) {
            in_array($problem->getStatusCode(), [400, 404], true) => true,
            $problem->getStatusCode() === 500 => $this->about($path) === null,
            default => false,
        };
    }

    /** A small file as text; nothing when it is not there. */
    public function text(string $path): ?string
    {
        $place = (string) tempnam(sys_get_temp_dir(), 'scanner');
        try {
            return $this->copy($path, $place) === true ? (string) file_get_contents($place, length: 1024 * 1024) : null;
        } finally {
            @unlink($place);
        }
    }

    /** @param array<string, mixed> $options */
    private function ask(string $path, array $options): \Illuminate\Http\Client\Response
    {
        return DaemonConnection::forNode($this->server->node)->request('GET', "/api/servers/{$this->server->uuid}/files/contents", ['query' => ['file' => '/'.$path]] + $options);
    }

    /**
     * Lines that leave out everything but these files, as in a .gitignore. Nothing when there are too many for that.
     *
     * @param  list<string>  $paths
     * @return list<string>|null
     */
    public static function only(array $paths): ?array
    {
        $lines = [];
        foreach ($paths as $path) {
            for ($folder = dirname($path); $folder !== '.'; $folder = dirname($folder)) {
                $lines[self::line($folder)] = true;
            }
            $lines[self::line($path)] = true;
            if (count($lines) > 990 || strlen($path) > 480) {
                return null;
            }
        }

        return ['*', ...array_keys($lines)];
    }

    private static function line(string $path): string
    {
        return '!/'.preg_replace('/([\\\\*?\[\]{}!# ])/', '\\\\$1', $path);
    }
}
