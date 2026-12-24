<?php

declare(strict_types=1);

namespace Scanner;

use Node\Program;
use Node\Trouble;
use Pterodactyl\Models\Server;
use Scanner\Models\Find;
use Scanner\Models\Look;

/** What the pages are told. */
final class Show
{
    /** @return array<string, mixed> */
    public static function look(Look $look): array
    {
        return [
            'id' => $look->id, 'why' => $look->why, 'whole' => $look->whole, 'status' => $look->status, 'step' => $look->step, 'files' => $look->files, 'done' => $look->done, 'total' => $look->total,
            'left_out' => $look->left_out, 'fresh' => $look->fresh, 'clamav' => $look->clamav, 'early' => $look->early, 'unread' => self::unread($look), 'blind' => $look->problem === 'blind', 'problem' => $look->problem === null ? null : self::problem($look->problem),
            'by' => $look->user?->username, 'created' => $look->created_at->toAtomString(), 'started' => $look->started_at?->toAtomString(), 'ended' => $look->ended_at?->toAtomString(),
        ];
    }

    /** Whether something was left out since the last time everything was read. A small look at new files says nothing about it. */
    private static function unread(Look $look): bool
    {
        $done = Look::query()->where('server_id', $look->server_id)->where('id', '<=', $look->id)->where('status', 'done');

        return $done->clone()->where('id', '>=', (int) $done->clone()->where('whole', true)->max('id'))->where(fn ($query) => $query->where('left_out', '>', 0)->orWhere('early', true))->exists();
    }

    /** @return array<string, mixed> */
    public static function find(Find $find, bool $path, bool $proof): array
    {
        return [
            'id' => $find->id, 'rule' => str_starts_with($find->rule, 'own:') ? 'own' : $find->rule, 'level' => $find->level, 'state' => $find->state, 'name' => $find->name,
            'text' => str_starts_with($find->rule, 'own:') ? Rules::text((int) substr($find->rule, 4)) : null,
            'path' => $path ? $find->path : ($find->path === null ? null : '?'), 'inside' => $path ? $find->inside : null, 'places' => $find->places, 'proof' => $proof ? $find->proof : null,
            'file' => $find->isFile(), 'marked' => $find->sum !== null, 'by' => $find->user?->username, 'first' => $find->first_at->toAtomString(), 'last' => $find->last_at->toAtomString(), 'done' => $find->done_at?->toAtomString(),
        ];
    }

    /** Why a server cannot be looked at now, as a sentence. */
    public static function whyNot(Server $server): ?string
    {
        if ($server->status !== null || $server->transfer !== null) {
            return (string) trans('ext-scanner::ui.no.server');
        }
        $why = Program::of($server)->whyNot('scan');

        return $why === null ? null : (new Trouble($why))->getMessage();
    }

    public static function problem(string $code): string
    {
        return match ($code) {
            'wings', 'failed', 'moved', 'blind', 'no_proof' => (string) trans("ext-scanner::ui.no.$code"),
            'not_ours' => (string) trans('ext-scanner::ui.no.never_started'),
            default => (new Trouble($code))->getMessage(),
        };
    }
}
