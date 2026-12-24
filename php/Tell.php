<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Pterodactyl\Models\User;
use Scanner\Models\Find;
use Scanner\Models\Look;

/** Mails about new finds that are sure or likely. Hints wait on the page. */
final class Tell
{
    /** Finds named in one mail. */
    private const int NAMED = 15;

    /** The owner of the panel gets one mail about everything new, at most every ten minutes. */
    private const int PAUSE = 600;

    public static function people(): void
    {
        // Not in the middle of a look: then there would be a mail for each step.
        $finds = Find::query()->with('server.user')->where('state', 'open')->whereNull('told_at')->whereIn('level', ['sure', 'likely'])
            ->whereNotIn('server_id', Look::query()->where('status', 'running')->select('server_id'))->orderByRaw("level = 'sure' desc")->orderBy('id')->limit(1000)->get()->filter(fn (Find $find): bool => $find->server !== null);
        if ($finds->isEmpty() || ! Cache::add('scanner:told', true, self::PAUSE)) {
            return;
        }
        Find::query()->whereIn('id', $finds->modelKeys())->update(['told_at' => now()]);
        // One mail for each person, about everything that is theirs.
        $owners = Options::get('mail') ? self::owners() : collect();
        foreach ($owners as $to) {
            self::send($to, true, $finds, url('/panel/scanner'));
        }
        if (! Options::get('mail_people')) {
            return;
        }
        // Whoever got the mail for the panel knows it.
        $told = $owners->map(fn (User|string $one): string => mb_strtolower($one instanceof User ? $one->email : $one));
        foreach ($finds->filter(fn (Find $find): bool => $find->server->user !== null)->groupBy(fn (Find $find): int => $find->server->owner_id) as $some) {
            $server = $some->first()->server;
            if (! $told->contains(mb_strtolower($server->user->email))) {
                self::send($server->user, false, $some, $some->unique('server_id')->count() === 1 ? url("/server/$server->uuidShort/security") : url('/'));
            }
        }
    }

    /** @param Collection<int, Find> $finds */
    private static function send(User|string $to, bool $owner, Collection $finds, string $link): void
    {
        $named = $finds->take(self::NAMED)->map(fn (Find $one): array => ['server' => $one->server->name, 'rule' => str_starts_with($one->rule, 'own:') ? 'own' : $one->rule, 'level' => $one->level, 'path' => $one->path, 'name' => $one->name])->values()->all();
        Later::run(self::class, 'mail', [$to instanceof User ? $to->id : $to, $owner, $named, $finds->count() - count($named), $link]);
    }

    /** From the queue. @param list<array{server: string, rule: string, level: string, path: string|null, name: string|null}> $named */
    public static function mail(int|string $to, bool $owner, array $named, int $more, string $link): void
    {
        $letter = new Letter($owner, $named, $more, $link);
        if (is_string($to)) {
            Notification::route('mail', $to)->notify($letter);

            return;
        }
        $user = User::query()->find($to);
        if ($user === null) {
            return;
        }
        // Zrzur Bot first: the names of the servers and how many, never a file, a path or what was in it. True: no mail of our own.
        if (! Zrzur::person($user, 'found', ['server' => implode(', ', array_slice(array_values(array_unique(array_column($named, 'server'))), 0, 3)), 'count' => count($named) + $more], $link)) {
            $user->notify($letter->locale($user->language ?? 'en'));
        }
    }

    /** @return Collection<int, User|string> */
    private static function owners(): Collection
    {
        $given = array_filter((array) Options::get('mail_to'), is_string(...));
        if ($given === []) {
            return User::query()->where('root_admin', true)->limit(20)->get()->toBase();
        }

        return collect($given)->map(fn (string $mail): User|string => User::query()->where('email', $mail)->first() ?? $mail)->values();
    }
}
