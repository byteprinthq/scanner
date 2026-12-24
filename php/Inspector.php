<?php

declare(strict_types=1);

namespace Scanner;

use ZipArchive;

/**
 * Reads one file closely: what the program on the node cannot tell, and the proof for what it did tell. Files are only ever read.
 */
final class Inspector
{
    /** The number of our rules. With a new one every file is read again. */
    public const string VERSION = '4';

    /** Rules that can be switched off, in the order people see them. */
    public const array RULES = ['list', 'known', 'test', 'miner', 'stealer', 'hidden', 'loader', 'web_shell', 'shell', 'run', 'disguise', 'program', 'clamav', 'start', 'busy'];

    /** Where Paper's bundled spark unpacks its profiler to, while the server runs. */
    private const string PAPERS_PLACE = '~^/?plugins/spark/tmp/spark-[0-9a-f]+-libasyncProfiler\.so\.tmp$~';

    /** The profiler in spark 1.10.191 as Paper brings it, for amd64 and aarch64 (SHA-256). A newer one is a finding until it is listed here. */
    public const array PAPERS_PROFILER = [
        '3c03ce90c8c34332480d14cb0a5b9eb380c0dbc0da915486b3348bcfaf026d61',
        '387d881ea5569ac0d138e024144efecfed8b760031b156404a16fc5ee782c4b1',
    ];

    /** One file inside an archive, and all of them together. */
    private const int PIECE = 8 * 1024 * 1024;

    private const int ALL = 200 * 1024 * 1024;

    private const string ADDRESS = '~https?://(\d{1,3}(?:\.\d{1,3}){3})(?::\d+)?[/\w.?=&-]*~';

    private int $left;

    private float $until;

    /** Whether something was too big or took too long. */
    public bool $cut = false;

    /** @var array<string, Hit> */
    private array $hits = [];

    /** The file on the server. A rule of the owner for "*.jar" means what is inside, too. */
    private string $path = '';

    /**
     * @param  list<string>  $off  rules the owner switched off
     * @param  list<OwnRule>  $own
     * @param  list<string>  $papers  SHA-256 sums of the files Paper itself unpacks
     */
    public function __construct(private readonly array $off = [], private readonly array $own = [], private readonly array $papers = self::PAPERS_PROFILER) {}

    /**
     * @param  string  $file  where it lies now
     * @param  string  $path  where it lies on the server
     * @param  bool  $java  the game runs in Java and needs no other programs
     * @return list<Hit> one for each rule
     */
    public function look(string $file, string $path, bool $java, float $seconds = 20): array
    {
        $this->path = $path;
        [$this->hits, $this->cut, $this->left, $this->until] = [[], false, self::ALL, microtime(true) + $seconds];
        $head = (string) file_get_contents($file, length: 8);
        if ($kind = self::program($head)) {
            $this->isProgram($path, $kind, $java, preg_match(self::PAPERS_PLACE, $path) === 1 && in_array(hash_file('sha256', $file), $this->papers, true));
        }
        if (str_starts_with($head, "PK\x03\x04")) {
            $this->archive($file, '', $path, 0);
        } else {
            $bytes = (string) file_get_contents($file, length: self::PIECE);
            $this->cut = filesize($file) > self::PIECE;
            $this->piece($bytes, $path, null);
        }

        return array_values($this->hits);
    }

    /** The first signs are enough to know a program: ELF for Linux, MZ for Windows. */
    public static function program(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, "\x7fELF") => 'ELF',
            str_starts_with($head, "MZ") && strlen($head) > 3 && ! ctype_print(substr($head, 2, 6)) => 'MZ',
            default => null,
        };
    }

    /** A program that calls itself something else, from its first signs only. */
    public static function disguised(string $path, string $head): bool
    {
        return self::program($head) !== null && self::couldHide($path);
    }

    public static function couldHide(string $path): bool
    {
        return Marks::isText($path) || preg_match('/\.(jar|zip|png|jpe?g|gif|webp|ogg|gz|dat|tmp|lock|bak|old)$/i', $path) === 1;
    }

    /** Whether a rule of the owner asks for this file. */
    public function wants(string $path): bool
    {
        return array_any($this->own, fn (OwnRule $one): bool => $one->names($path));
    }

    private function isProgram(string $path, string $kind, bool $java, bool $papers): void
    {
        $what = $kind === 'ELF' ? 'Linux program (ELF)' : 'Windows program (MZ)';
        if (self::disguised($path, $kind === 'ELF' ? "\x7fELF" : "MZ\x90\x00")) {
            // Paper's own file, by its place and every byte of it: still shown, but only as a note.
            $this->hit('disguise', $papers ? 'hint' : 'likely', null, $papers ? "$what, Paper's own spark profiler" : $what);
            // Libraries that plugins unpack belong to them.
        } elseif ($java && ! preg_match('/\.(so(\.\d+)*|dll|dylib|jnilib)$/i', $path)) {
            $this->hit('program', 'hint', null, $what);
        }
    }

    private function archive(string $file, string $above, string $path, int $deep): void
    {
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            $this->cut = true;

            return;
        }
        $config = null;
        for ($at = 0; $at < $zip->numFiles; $at++) {
            if ($at >= 60_000 || $this->left <= 0 || microtime(true) > $this->until) {
                $this->cut = true;
                break;
            }
            $about = $zip->statIndex($at);
            if ($about === false || $about['size'] === 0 || str_ends_with($about['name'], '/')) {
                continue;
            }
            $name = mb_scrub($about['name']);
            if ($about['name'] === 'plugin-config.bin') {
                $config = $above.$name;
            }
            $jar = preg_match('/\.(jar|zip)$/i', $name) === 1;
            if (! $jar && ! $this->reads($name)) {
                continue;
            }
            if ($about['size'] > ($jar ? 4 : 1) * self::PIECE) {
                $this->cut = true;

                continue;
            }
            // PHP takes the whole length asked for from the memory, however small the file is. One byte more than it says, so that a wrong size is noticed.
            $bytes = $zip->getFromIndex($at, $about['size'] + 1);
            if ($bytes === false) {
                // With a password on it, or broken.
                $this->cut = true;

                continue;
            }
            $this->left -= strlen($bytes);
            if ($jar && $deep < 2 && str_starts_with($bytes, "PK\x03\x04")) {
                $inner = (string) tempnam(sys_get_temp_dir(), 'scanner');
                try {
                    file_put_contents($inner, $bytes);
                    unset($bytes);
                    $this->archive($inner, "$above$name!", $path, $deep + 1);
                } finally {
                    @unlink($inner);
                }
            } else {
                $this->cut = $this->cut || $jar;
                $this->piece($bytes, $name, $above.$name);
            }
        }
        $zip->close();
        // The mark PaperMC named in September 2022. The name alone could be a coincidence, so it is not called sure.
        if ($config !== null) {
            $this->hit('known', 'likely', $config, 'plugin-config.bin');
        }
    }

    private function reads(string $name): bool
    {
        return preg_match('/\.(class|sh|js|py|php|ps1|bat|cmd)$/i', $name) === 1 || $this->own !== [] && array_any($this->own, fn (OwnRule $one): bool => $one->wants($name));
    }

    private function piece(string $bytes, string $name, ?string $inside): void
    {
        if (str_starts_with($bytes, "\xca\xfe\xba\xbe")) {
            $this->javaClass($bytes, $inside);
        } elseif (preg_match('/(\.(sh|bash|zsh|py|js|php|ps1|bat|cmd)|(^|\/)[^.\/]+)$/i', $name)) {
            $this->script($bytes, $inside);
        }
        foreach ($this->own as $rule) {
            if (! isset($this->hits["own:$rule->id"]) && ($rule->wants($inside ?? $name) || $rule->names($this->path)) && ($proof = $rule->look($bytes, $this->until)) !== null) {
                $this->hit("own:$rule->id", $rule->level, $inside, $proof, $rule->name);
            }
            $this->cut = $this->cut || $rule->gaveUp;
        }
    }

    private function javaClass(string $bytes, ?string $inside): void
    {
        foreach (Hidden::texts($bytes, $this->cut) as $text) {
            foreach (Marks::KNOWN as $word) {
                if (str_contains($text, $word)) {
                    $this->hit('known', 'sure', $inside, Marks::clean($text));
                }
            }
            if (preg_match('~https?://\S{4}|^\d{1,3}(\.\d{1,3}){3}$|/bin/(ba)?sh\b|cmd\.exe|powershell|java\.io\.tmpdir|URLClassLoader|getRuntime~i', $text)) {
                $this->hit('hidden', 'likely', $inside, Marks::clean($text));
            }
        }
        // Fetches something from a bare number address and runs it. Honest software has a name to fetch from.
        if (preg_match(self::ADDRESS, $bytes, $found, PREG_OFFSET_CAPTURE)
            && filter_var($found[1][0], FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && preg_match('~java/net/URLClassLoader|defineClass|java/lang/ProcessBuilder|java/lang/Runtime\b.*\bexec\b~s', $bytes)) {
            $this->hit('loader', 'likely', $inside, Marks::clean($found[0][0]));
        }
        $this->cut = $this->cut || preg_last_error() !== PREG_NO_ERROR;
    }

    /** Also used for the start command. */
    public static function runs(string $text): ?string
    {
        // Something from the internet or something packed goes straight into a shell.
        if (preg_match('/(\b(curl|wget)\b[^\n|;]{0,400}|\bbase64\s+(-d|-D|--decode)\b[^\n|;]{0,200})\|\s*(sudo\s+)?((ba|z|da)?sh|python3?|perl)\b/', $text, $found, PREG_OFFSET_CAPTURE)) {
            return Marks::around($text, $found[0][1], strlen($found[0][0]));
        }

        return null;
    }

    private function script(string $bytes, ?string $inside): void
    {
        // Many honest installers do this too.
        if (($proof = self::runs($bytes)) !== null) {
            $this->hit('run', 'hint', $inside, $proof);
        }
        $this->cut = $this->cut || preg_last_error() !== PREG_NO_ERROR;
    }

    /** The first place counts, unless a later one is surer. */
    private function hit(string $rule, string $level, ?string $inside, ?string $proof, ?string $name = null): void
    {
        if (in_array($rule, $this->off, true) || isset($this->hits[$rule]) && Hit::LEVELS[$this->hits[$rule]->level] >= Hit::LEVELS[$level]) {
            return;
        }
        $this->hits[$rule] = new Hit($rule, $level, $inside === null ? null : mb_strimwidth($inside, 0, 500, '...'), $proof, $name);
    }
}
