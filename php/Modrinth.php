<?php

declare(strict_types=1);

namespace Scanner;

use Scanner\Models\Look;

/**
 * Only when the owner switched it on: asks Modrinth whether it publishes exactly this file. The SHA-1 checksums of files with a find are
 * sent, nothing else. The answer is shown beside the find and changes nothing by itself.
 */
final class Modrinth
{
    private const string API = 'https://api.modrinth.com/v2';

    public static function name(Look $look): void
    {
        $finds = Finds::of($look)->where('state', 'open')->where('level', '!=', 'sure')->whereNull('name')->whereNotNull('sum')->where('path', 'like', '%.jar')->limit(100)->get();
        if ($finds->isEmpty()) {
            return;
        }
        $known = Outside::to(self::API)->post(self::API.'/version_files', ['hashes' => $finds->pluck('sum')->unique()->values()->all(), 'algorithm' => 'sha1'])->throw()->json();
        foreach ($finds as $find) {
            if (is_string($name = $known[$find->sum]['name'] ?? null)) {
                $find->update(['name' => 'Modrinth: '.mb_strimwidth(Marks::clean($name), 0, 150, '...')]);
            }
        }
    }
}
