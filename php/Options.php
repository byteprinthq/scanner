<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** What the owner of the panel decided. Read anew each time: the queue lives long and would remember old answers. */
final class Options
{
    private const array DEFAULTS = [
        'changes' => true, 'night' => true, 'night_from' => 2, 'night_until' => 6, 'whole_days' => 7, 'at_once' => 1,
        'mail' => true, 'mail_to' => [], 'mail_people' => true, 'stop' => false, 'busy_hours' => 3, 'modrinth' => false, 'keep_days' => 60,
        // Changed on our own page.
        'off' => [],
    ];

    private static ?ExtensionSettings $now = null;

    /** @return list<Setting> */
    public static function form(): array
    {
        $say = fn (string $key): string => (string) trans("ext-scanner::settings.$key");
        $make = fn (string $key, array $rules, string $field): Setting => Setting::make($key, $key, self::DEFAULTS[$key], $rules)->field($field)->label($say($key))->help($say("{$key}_help"));

        return [
            $make('changes', ['boolean'], 'toggle'),
            $make('night', ['boolean'], 'toggle'),
            $make('night_from', ['integer', 'between:0,23'], 'number'),
            $make('night_until', ['integer', 'between:0,23'], 'number'),
            $make('whole_days', ['integer', 'between:1,365'], 'number'),
            $make('at_once', ['integer', 'between:1,2'], 'number'),
            $make('mail', ['boolean'], 'toggle'),
            Setting::make('mail_to', 'mail_to', [], ['array'])->list(['email', 'max:191'], 20)->label($say('mail_to'))->help($say('mail_to_help')),
            $make('mail_people', ['boolean'], 'toggle'),
            $make('stop', ['boolean'], 'toggle'),
            $make('busy_hours', ['integer', 'between:1,48'], 'number'),
            $make('modrinth', ['boolean'], 'toggle'),
            $make('keep_days', ['integer', 'between:7,3650'], 'number'),
        ];
    }

    public static function fresh(): void
    {
        self::$now = new ExtensionSettings('scanner');
    }

    public static function get(string $key): mixed
    {
        self::$now ?? self::fresh();

        return self::$now->get($key, self::DEFAULTS[$key]) ?? self::DEFAULTS[$key];
    }

    /** @return list<string> */
    public static function off(): array
    {
        return array_values(array_intersect((array) self::get('off'), Inspector::RULES));
    }

    /** @param list<string> $off */
    public static function setOff(array $off): void
    {
        self::fresh();
        self::$now->set('off', array_values($off));
    }

    /** @return list<OwnRule> */
    public static function own(): array
    {
        return DB::table('scanner_rules')->where('on', true)->orderBy('id')->get()->map(fn (object $one): OwnRule => new OwnRule(
            (int) $one->id, $one->name, $one->level, (array) json_decode($one->files, true), (array) json_decode($one->words, true), (bool) $one->every, $one->pattern,
        ))->all();
    }

    /** Changes when a file has to be read again although it is the same: other rules read it. */
    public static function rules(): string
    {
        return substr(md5(Inspector::VERSION.json_encode(DB::table('scanner_rules')->where('on', true)->orderBy('id')->get(['id', 'level', 'files', 'words', 'every', 'pattern'])).json_encode(self::off())), 0, 8);
    }
}
