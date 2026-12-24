<?php

declare(strict_types=1);

namespace Scanner;

/**
 * Text that a Java class hides as a row of numbers: `new byte[]{104, 116, 116, 112, …}`. The compiler writes each number as "copy the
 * array, push the place, push the value, store". Those rows are read here and turned back into text. Nothing is run.
 */
final class Hidden
{
    private const string PLACE = '(?:[\x03-\x08]|\x10[\x00-\xff]|\x11[\x00-\xff]{2})';

    private const string VALUE = '(?:[\x02-\x08]|\x10[\x00-\xff]|\x11[\x00-\xff]{2})';

    /** Rows nobody would read in a class full of tables. */
    private const int MOST = 400;

    /** Numbers read at once: a longer row is put together again, because the search gives up on very long ones. */
    private const int ONCE = 200;

    /**
     * @param  bool  $cut  set when not everything was read
     * @return list<string> texts of four signs or more
     */
    public static function texts(string $class, bool &$cut = false): array
    {
        if (preg_match_all('/(?:\x59'.self::PLACE.self::VALUE.'[\x54\x55]){4,'.self::ONCE.'}+/s', $class, $found, PREG_OFFSET_CAPTURE) === false) {
            $cut = true;

            return [];
        }
        $rows = [];
        $end = -1;
        foreach ($found[0] as [$row, $at]) {
            $at === $end ? $rows[array_key_last($rows)] .= $row : $rows[] = $row;
            $end = $at + strlen($row);
        }
        $cut = $cut || count($rows) > self::MOST;
        $texts = [];
        foreach (array_slice($rows, 0, self::MOST) as $row) {
            $text = self::read($row);
            if ($text !== '' && ! preg_match('/[^\x09\x0a\x0d\x20-\x7e]/', $text)) {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    private static function read(string $row): string
    {
        $text = '';
        for ($at = 0, $end = strlen($row); $at < $end; $at += 2) {
            $at++;
            [, $at] = self::number($row, $at);
            [$value, $at] = self::number($row, $at);
            $text .= $value < 0 || $value > 255 ? "\0" : chr($value);
            $at--;
        }

        return $text;
    }

    /** @return array{int, int} the number and the place behind it */
    private static function number(string $row, int $at): array
    {
        $code = ord($row[$at]);

        return match ($code) {
            0x10 => [ord($row[$at + 1]) << 56 >> 56, $at + 2],
            0x11 => [(ord($row[$at + 1]) << 8 | ord($row[$at + 2])) << 48 >> 48, $at + 3],
            default => [$code - 3, $at + 1],
        };
    }
}
