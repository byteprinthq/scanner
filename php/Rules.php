<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Scanner\Models\Find;

/** The rules the owner writes: checked, then kept as data. */
final class Rules
{
    public const int MOST = 50;

    /** @var array<int, string|null> */
    private static array $texts = [];

    /** What the owner tells people about a find of this rule. */
    public static function text(int $id): ?string
    {
        return self::$texts[$id] ??= DB::table('scanner_rules')->where('id', $id)->value('text');
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return DB::table('scanner_rules')->orderBy('id')->get()->map(fn (object $one): array => [
            'id' => $one->id, 'name' => $one->name, 'on' => (bool) $one->on, 'level' => $one->level, 'files' => json_decode($one->files), 'words' => json_decode($one->words), 'every' => (bool) $one->every, 'pattern' => $one->pattern, 'text' => $one->text,
        ])->all();
    }

    /** What is said about a field that is not right. The panel's own sentences are only there in English. @return array<string, string> */
    public static function says(): array
    {
        $say = fn (string $key): string => (string) trans("ext-scanner::ui.no.$key");

        return ['words.*.min' => $say('short_word'), 'files.*.not_regex' => $say('file_name'), 'required' => $say('empty'), 'max' => $say('long'), 'string' => $say('empty')];
    }

    /** @param array<string, mixed> $input */
    public static function save(?int $id, array $input): void
    {
        $rule = validator($input, [
            'name' => ['required', 'string', 'max:80'], 'on' => ['required', 'boolean'], 'level' => ['required', 'in:sure,likely,hint'],
            'files' => ['present', 'array', 'max:20'], 'files.*' => ['required', 'string', 'max:200', 'not_regex:/[\x00-\x1f\\\\]/'],
            'words' => ['present', 'array', 'max:50'], 'words.*' => ['required', 'string', 'min:4', 'max:200'],
            'every' => ['required', 'boolean'], 'pattern' => ['nullable', 'string', 'max:500'], 'text' => ['required', 'string', 'max:500'],
        ], self::says())->validate();
        $rule['pattern'] = ($rule['pattern'] ?? '') === '' ? null : $rule['pattern'];
        $no = fn (string $field, string $why): never => throw ValidationException::withMessages([$field => (string) trans("ext-scanner::ui.no.$why")]);
        if ($rule['words'] === [] && $rule['pattern'] === null) {
            $no('words', 'nothing');
        }
        if ($rule['pattern'] !== null && ($wrong = OwnRule::wrong($rule['pattern'])) !== null) {
            $no('pattern', "pattern_$wrong");
        }
        if ($id === null && DB::table('scanner_rules')->count() >= self::MOST) {
            $no('name', 'many_rules');
        }
        $row = ['name' => trim($rule['name']), 'on' => $rule['on'], 'level' => $rule['level'], 'files' => json_encode(array_values($rule['files'])), 'words' => json_encode(array_values($rule['words'])), 'every' => $rule['every'], 'pattern' => $rule['pattern'], 'text' => trim($rule['text']), 'updated_at' => now()];
        if ($id === null) {
            DB::table('scanner_rules')->insert($row + ['created_at' => now()]);
        } else {
            abort_if(DB::table('scanner_rules')->where('id', $id)->update($row) === 0, 404);
            $row['on'] || self::forget("own:$id");
        }
    }

    public static function delete(int $id): void
    {
        abort_if(DB::table('scanner_rules')->where('id', $id)->delete() === 0, 404);
        self::forget("own:$id");
        DB::table('scanner_fine')->where('rule', "own:$id")->delete();
    }

    /** A rule that is off says nothing any more. Its files are read again at the next look, so that the find comes back when the rule is on by then. */
    public static function forget(string $rule): void
    {
        foreach (Find::query()->where('rule', $rule)->whereIn('state', ['open', 'fine'])->lazyById(500) as $find) {
            $find->path === null || DB::table('scanner_files')->where('server_id', $find->server_id)->where('mark', md5($find->path))->update(['rules' => '']);
            $find->update(['state' => 'gone', 'done_at' => now()]);
        }
    }
}
