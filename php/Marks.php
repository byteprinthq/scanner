<?php

declare(strict_types=1);

namespace Scanner;

/** Words that give harmful files away, and how a place in a file is shown to people. */
final class Marks
{
    /** Names and addresses of families that spread through plugins and mods. */
    public const array KNOWN = ['85.217.144.130', 'files-8ie.pages.dev', 'dev/neko/nekoclient', 'files.skyrage.de', 'connect.skyrage.de', 'kernel-certs-debug'];

    /** What the rules of the program on the node wait for, to show the place again. */
    private const array NODE = [
        'test' => ['EICAR-STANDARD-ANTIVIRUS'],
        'miner' => ['stratum+tcp://', 'stratum+ssl://', 'stratum1+tcp://', 'stratum2+tcp://', 'xmrig', 'XMRig'],
        'known' => self::KNOWN,
        'shell' => ['/dev/tcp/', 'nc -e /bin/', 'ncat -e /bin/', 'pty.spawn('],
        'web_shell' => ['eval(base64_decode(', 'eval(gzinflate(', 'eval(str_rot13(', 'assert($_', 'eval($_', 'system($_', 'passthru($_', 'shell_exec($_'],
        'stealer' => ['discord.com/api/webhooks/', 'discordapp.com/api/webhooks/', 'Local Storage', 'Login Data'],
    ];

    /** Files people read or fill in. A word in one of them does nothing by itself. */
    private const string TEXT = '/\.(txt|md|ya?ml|json5?|toml|properties|conf|cfg|ini|log|csv|html?|lang|xml|css|svg)$/i';

    public static function isText(string $path): bool
    {
        return preg_match(self::TEXT, $path) === 1;
    }

    /** The place that made a rule of the node speak. */
    public static function show(string $rule, string $bytes): ?string
    {
        foreach (self::NODE[$rule] ?? [] as $word) {
            if (($at = strpos($bytes, $word)) !== false) {
                return self::around($bytes, $at, strlen($word));
            }
        }

        return null;
    }

    /** Names that announce something secret, with what stands around them: `client_secret`, `rcon.password`, `AWS_SECRET_ACCESS_KEY`. */
    private const string SECRET = '[\w.-]*(?:pass(?:word|wd|phrase|wort|code)?|pwd|secret|token|credentials?|session(?:[ _-]?id)?|auth(?:orization|key)?|(?:api|access|private|license|encryption|signing|secret)[ _.-]?key)[\w.-]*';

    /** The place with a little of what is around it, in one line, without passwords and keys. */
    public static function around(string $bytes, int $at, int $long): string
    {
        // More than is shown: a password must not lose the word before it that gives it away.
        $from = max(0, $at - 300);
        // A piece of a binary file ends where its text ends.
        $before = (string) preg_replace('/^.*[^\x20-\x7e]/s', '', substr($bytes, $from, $at - $from));
        $after = (string) preg_replace('/[^\x20-\x7e].*$/s', '', substr($bytes, $at + $long, 300));
        $all = self::hide($before.substr($bytes, $at, $long).$after);

        return self::short(substr($all, max(0, min(strlen($all), strlen(self::hide($before))) - 40)));
    }

    public static function clean(string $text): string
    {
        return self::short(self::hide($text));
    }

    private static function short(string $text): string
    {
        return mb_strimwidth(trim((string) preg_replace('/[\s\p{C}]+/u', ' ', mb_scrub($text))), 0, 200, '...');
    }

    /** Rather too much than too little. A pattern that gives up leaves nothing to show. */
    private static function hide(string $text): string
    {
        $value = '(?:"[^"\r\n]*"?|\'[^\'\r\n]*\'?|`[^`\r\n]*`?|[^\s"\',;&]+)';

        return (string) preg_replace([
            '~-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|\z)~s',
            '~(webhooks/\d{1,30}/)[\w-]+~',
            // Name and password in an address.
            '~(?<=://)[^\s/@]+(?=@)~',
            // Keys everybody knows by their shape.
            '~\beyJ[\w-]{6,}\.[\w-]{6,}(?:\.[\w-]*)?~',
            '~\b(?:gh[pousr]_\w{20,}|github_pat_\w{20,}|glpat-[\w-]{16,}|xox[abeprs]-[\w-]{10,}|sk[-_][\w-]{20,}|AKIA[0-9A-Z]{16}|AIza[\w-]{30,}|ptl[acr]_\w{20,}|mfa\.[\w-]{60,}|[MNO][\w-]{22,28}\.[\w-]{6}\.[\w-]{27,})~',
            '~\b((?:Bearer|Basic|Digest|Bot)\s+)(?!\.\.\.)[^\s"\',;]{4,}~i',
            // password=x, "secret": "x y", token => x, password is x.
            '~('.self::SECRET.'["\'`]?\s*(?:[=:]>?|=>|\bis\b)\s*)(?!(?:Bearer|Basic|Digest|Bot)\s)'.$value.'~i',
            // --password x, and the short options that programs take a password after.
            '~(--?'.self::SECRET.'\s+)(?!-)'.$value.'~i',
            '~((?<![\w-])-(?:p|pw|P)\s+)(?!-)'.$value.'~',
            '~(\b(?:mysql|mysqldump|mysqladmin|mariadb|mariadb-dump|sshpass)\b[^\n]{0,200}?\s-p)(?!\s)'.$value.'~',
            '~(\b(?:curl|wget)\b[^\n]{0,200}?\s(?:-u|--user)[\s=]*)'.$value.'~',
        ], ['...', '$1...', '...', '...', '...', '$1...', '$1...', '$1...', '$1...', '$1...', '$1...'], $text);
    }
}
