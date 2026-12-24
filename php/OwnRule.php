<?php

declare(strict_types=1);

namespace Scanner;

/** A rule the owner wrote. It is data: words or a pattern to look for, never something that is run. */
final class OwnRule
{
    /** Steps a pattern may take for one file. After that it is given up, so that a careless one cannot hold up the panel. */
    private const string LIMIT = '(*LIMIT_MATCH=200000)(*NO_JIT)';

    /** Signs read at once, and how many of them the next piece reads again. A place that fits may be this long at the edge of two pieces. */
    private const int PIECE = 20_000;

    private const int OVER = 4_000;

    /** Seconds for one file. */
    private const int SECONDS = 4;

    /**
     * @param  list<string>  $files  names with * and ?; none: all files that are read
     * @param  list<string>  $words
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $level,
        private readonly array $files,
        private readonly array $words,
        private readonly bool $every,
        private readonly ?string $pattern,
    ) {}

    /** What is wrong with a pattern: `shape`, `empty` (it fits on everything) or `slow`. */
    public static function wrong(string $pattern): ?string
    {
        if (str_starts_with($pattern, '(*') || str_contains($pattern, "\0") || @preg_match(self::whole($pattern), '') === false) {
            return 'shape';
        }
        if (preg_match(self::whole($pattern), '') === 1) {
            return 'empty';
        }
        // Rows of one sign are what careless repetitions stumble over.
        foreach (['a', '0', ' ', '/', 'ab', 'a.', "a\n"] as $piece) {
            $from = hrtime(true);
            $end = @preg_match(self::whole($pattern), str_repeat($piece, (int) (20_000 / strlen($piece)))."\x01");
            if ($end === false || hrtime(true) - $from > 250_000_000) {
                return 'slow';
            }
        }

        return null;
    }

    /** Asks for files like this one by name. A rule for all files is content with those that are read anyway. */
    public function names(string $path): bool
    {
        return $this->files !== [] && $this->wants($path);
    }

    public function wants(string $path): bool
    {
        $name = basename($path);

        return $this->files === [] || array_any($this->files, fn (string $one): bool => fnmatch(mb_strtolower($one), mb_strtolower(str_contains($one, '/') ? $path : $name)));
    }

    /** Whether the last text could not be read to its end with the pattern. */
    public bool $gaveUp = false;

    /** The place that fits. "Nothing" only counts when `gaveUp` is false. */
    public function look(string $bytes, float $until = INF): ?string
    {
        $this->gaveUp = false;
        $first = null;
        foreach ($this->words as $word) {
            $at = strpos($bytes, $word);
            if ($at === false && $this->every) {
                return null;
            }
            $first ??= $at === false ? null : [$at, strlen($word)];
        }
        if ($this->words !== [] && $first === null) {
            return null;
        }
        if ($this->pattern !== null && ($first = $this->search($bytes, min($until, microtime(true) + self::SECONDS))) === null) {
            return null;
        }

        return $first === null ? null : Marks::around($bytes, ...$first);
    }

    /**
     * The pattern in pieces that overlap, each about as long as the text it was tried with on saving. So the time grows with the file and not with its square.
     *
     * @return array{int, int}|null
     */
    private function search(string $bytes, float $until): ?array
    {
        $end = strlen($bytes);
        for ($at = 0; $at === 0 || $at < $end; $at += self::PIECE - self::OVER) {
            if (microtime(true) > $until) {
                $this->gaveUp = true;

                return null;
            }
            // What stands before a piece is there for the pattern to look back at; "^" does not fit in the middle of a file.
            $back = min($at, 64);
            for ($long = self::PIECE; ; $long *= 4) {
                $fits = @preg_match(self::whole((string) $this->pattern), substr($bytes, $at - $back, $back + $long), $found, PREG_OFFSET_CAPTURE, $back);
                // At the edge of a piece "$" would fit although the text goes on: then more of it is read.
                if ($fits !== 1 || $at + $long >= $end || $found[0][1] + strlen($found[0][0]) < $back + $long || $long > 4 * self::PIECE) {
                    break;
                }
            }
            if ($fits === 1) {
                return [$at - $back + $found[0][1], min(120, strlen($found[0][0]))];
            }
            $this->gaveUp = $this->gaveUp || $fits === false;
        }

        return null;
    }

    private static function whole(string $pattern): string
    {
        return "\x02".self::LIMIT.$pattern."\x02";
    }
}
