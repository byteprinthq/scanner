<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Scanner\Models\Find;
use Scanner\Models\Look;

/** The page "Security" of one server. */
final class ServerController
{
    public function page(Request $request, Server $server): JsonResponse
    {
        $user = $this->may($request, $server, 'view', 'file.read');
        $can = fn (string $right): bool => $user->can($right, $server);
        [$proof, $act] = [$can('file.read-content'), $can('ext.scanner.act')];
        $finds = Find::query()->with('user')->where('server_id', $server->id)->whereIn('state', ['open', 'away', 'fine'])->orderByRaw("case level when 'sure' then 0 when 'likely' then 1 else 2 end")->orderByDesc('id')->limit(300)->get();
        $times = DB::table('scanner_servers')->where('server_id', $server->id)->first();
        $looks = Look::query()->with('user')->where('server_id', $server->id)->latest('id')->limit(15)->get();
        $part = DB::table('scanner_files')->where('server_id', $server->id)->where('part', true);
        $open = $looks->first(fn (Look $look): bool => in_array($look->status, Look::OPEN, true));

        return new JsonResponse([
            'why_not' => Show::whyNot($server),
            'now' => $open === null ? null : Show::look($open),
            'looks' => $looks->whereNotIn('status', Look::OPEN)->map(Show::look(...))->values(),
            'checked' => $times?->checked_at === null ? null : now()->parse($times->checked_at)->toAtomString(),
            'soon' => $times?->due_at !== null,
            'night' => Options::get('night') ? ['from' => (int) Options::get('night_from'), 'until' => (int) Options::get('night_until'), 'zone' => config('app.timezone')] : null,
            'changes' => (bool) Options::get('changes'),
            'part' => ['count' => $part->count(), 'names' => $part->clone()->orderBy('id')->limit(3)->pluck('path')],
            'finds' => $finds->map(fn (Find $find): array => Show::find($find, true, $proof)),
            'can' => ['scan' => $can('ext.scanner.scan') && Allowed::limit($server, 'check', true), 'away' => $act && $can('file.delete'), 'back' => $act && $can('file.create'), 'fine' => $act, 'sure' => (bool) $user->root_admin],
        ]);
    }

    /** Only numbers, for the menu and the console page. */
    public function count(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view', 'file.read');

        return new JsonResponse(self::counts($request->user(), $server));
    }

    /** @return array{sure: int, likely: int, hint: int} nothing for whoever may not see the finds */
    public static function counts(User $user, Server $server): array
    {
        if (! $user->can('ext.scanner.view', $server) || ! $user->can('file.read', $server)) {
            return ['sure' => 0, 'likely' => 0, 'hint' => 0];
        }
        $many = Find::query()->where('server_id', $server->id)->where('state', 'open')->selectRaw('level, count(*) as many')->groupBy('level')->pluck('many', 'level');

        return ['sure' => (int) ($many['sure'] ?? 0), 'likely' => (int) ($many['likely'] ?? 0), 'hint' => (int) ($many['hint'] ?? 0)];
    }

    public function advice(Request $request, Server $server): JsonResponse
    {
        $user = $this->may($request, $server, 'view', 'file.read', 'file.read-content');

        return new JsonResponse($server->status !== null ? ['game' => false, 'items' => []] : (new Advice($server))->all($user));
    }

    public function look(Request $request, Server $server): JsonResponse
    {
        $user = $this->may($request, $server, 'scan', 'file.read');
        // The server's plan may leave the button out; checks after changes and at night go on.
        abort_unless((bool) Allowed::limit($server, 'check', true), 403);
        $whole = $request->validate(['whole' => ['required', 'boolean']])['whole'];
        if (($why = Show::whyNot($server)) !== null) {
            return new JsonResponse(['message' => $why, 'errors' => [['code' => 'scanner', 'status' => '409', 'detail' => $why]]], 409);
        }
        if (! RateLimiter::attempt("scanner:look:$server->id", 12, fn (): bool => true, 3600)) {
            throw new Refused('often', 429);
        }

        return new JsonResponse(Show::look(Plan::ask($server, 'button', (bool) $whole, $user)), 202);
    }

    public function away(Request $request, Server $server, int $find): JsonResponse
    {
        $user = $this->may($request, $server, 'act', 'file.delete');
        Acts::away($server, $this->find($server, $find), $user);

        return $this->page($request, $server);
    }

    public function back(Request $request, Server $server, int $find): JsonResponse
    {
        $user = $this->may($request, $server, 'act', 'file.create');
        Acts::back($server, $this->find($server, $find), $user);

        return $this->page($request, $server);
    }

    public function delete(Request $request, Server $server, int $find): JsonResponse
    {
        $user = $this->may($request, $server, 'act', 'file.delete');
        Acts::delete($server, $this->find($server, $find), $user);

        return $this->page($request, $server);
    }

    public function fine(Request $request, Server $server, int $find): JsonResponse
    {
        $user = $this->may($request, $server, 'act');
        $one = $this->find($server, $find);
        // Otherwise whoever put a miner on a server could silence it.
        if ($one->level === 'sure' && ! $user->root_admin) {
            throw new Refused('sure', 403);
        }
        Acts::fine($server, $one, $user, false);

        return $this->page($request, $server);
    }

    public function notFine(Request $request, Server $server, int $find): JsonResponse
    {
        $user = $this->may($request, $server, 'act');
        Acts::notFine($server, $this->find($server, $find), (bool) $user->root_admin);

        return $this->page($request, $server);
    }

    private function find(Server $server, int $id): Find
    {
        return Find::query()->where('server_id', $server->id)->findOrFail($id);
    }

    /** Our own right, and those of the panel for the same thing. */
    private function may(Request $request, Server $server, string $right, string ...$also): User
    {
        /** @var User $user */
        $user = $request->user();
        foreach (["ext.scanner.$right", ...($right === 'view' ? [] : ['ext.scanner.view']), ...$also] as $one) {
            abort_unless($user->can($one, $server), 403);
        }

        return $user;
    }
}
