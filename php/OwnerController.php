<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Scanner\Models\Find;
use Scanner\Models\Look;
use Throwable;

/** The page of the owner of the panel. The panel lets only administrators through to these routes. */
final class OwnerController
{
    private const int PAGE = 25;

    /** Every server, the heaviest first. */
    public function servers(Request $request): JsonResponse
    {
        $ask = $request->validate(['page' => ['integer', 'between:1,10000'], 'search' => ['nullable', 'string', 'max:100'], 'only' => ['nullable', 'in:finds,never']]);
        $weight = 'sum(case level when \'sure\' then '.Hit::LEVELS['sure'].' when \'likely\' then '.Hit::LEVELS['likely'].' else '.Hit::LEVELS['hint'].' end)';
        $finds = DB::table('scanner_finds')->where('state', 'open')->groupBy('server_id')->selectRaw("server_id, $weight as weight, sum(level = 'sure') as sure, sum(level = 'likely') as likely, sum(level = 'hint') as hint");
        $quiet = DB::table('scanner_finds')->where('state', 'fine')->groupBy('server_id')->selectRaw('server_id, count(*) as fine');
        $page = Server::query()->with(['node', 'user', 'transfer'])->leftJoinSub($finds, 'f', 'f.server_id', '=', 'servers.id')->leftJoinSub($quiet, 'q', 'q.server_id', '=', 'servers.id')->leftJoin('scanner_servers as s', 's.server_id', '=', 'servers.id')
            ->when($ask['search'] ?? null, function ($query, string $text): void {
                $like = '%'.addcslashes($text, '%_\\').'%';
                $query->where(fn ($query) => $query->where('servers.name', 'like', $like)->orWhere('servers.uuid', 'like', $like)->orWhereHas('user', fn ($query) => $query->where('username', 'like', $like)));
            })
            ->when(($ask['only'] ?? null) === 'finds', fn ($query) => $query->whereNotNull('f.weight'))
            ->when(($ask['only'] ?? null) === 'never', fn ($query) => $query->whereNull('s.checked_at'))
            ->orderByRaw('coalesce(f.weight, 0) desc')->orderBy('servers.name')->orderBy('servers.id')
            ->select(['servers.*', 'f.sure', 'f.likely', 'f.hint', 'q.fine', 's.checked_at'])->paginate(self::PAGE);
        $looks = Look::query()->whereIn('id', Look::query()->whereIn('server_id', $page->pluck('id'))->groupBy('server_id')->selectRaw('max(id)'))->get()->keyBy('server_id');
        $many = Find::query()->where('state', 'open')->selectRaw('level, count(distinct server_id) as many')->groupBy('level')->pluck('many', 'level');

        return new JsonResponse([
            'servers' => $page->map(fn (Server $one): array => [
                'id' => $one->uuidShort, 'name' => $one->name, 'owner' => $one->user?->username, 'node' => $one->node->name, 'sure' => (int) $one->sure, 'likely' => (int) $one->likely, 'hint' => (int) $one->hint, 'fine' => (int) $one->fine,
                'checked' => $one->checked_at === null ? null : now()->parse($one->checked_at)->toAtomString(), 'look' => ($look = $looks->get($one->id)) === null ? null : Show::look($look), 'why_not' => Show::whyNot($one),
            ]),
            'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'all' => $page->total(),
            'sum' => ['sure' => (int) ($many['sure'] ?? 0), 'likely' => (int) ($many['likely'] ?? 0), 'hint' => (int) ($many['hint'] ?? 0), 'never' => Server::query()->whereNotIn('id', DB::table('scanner_servers')->whereNotNull('checked_at')->select('server_id'))->count(), 'waiting' => Look::query()->whereIn('status', Look::OPEN)->count()],
        ]);
    }

    public function finds(string $short): JsonResponse
    {
        $all = Find::query()->with('user')->where('server_id', $this->server($short)->id)->whereIn('state', ['open', 'away', 'fine'])->orderByRaw("case level when 'sure' then 0 when 'likely' then 1 else 2 end")->orderByDesc('id')->limit(300)->get();

        return new JsonResponse(['finds' => $all->map(fn (Find $one): array => Show::find($one, true, true))]);
    }

    public function look(Request $request, string $short): JsonResponse
    {
        $server = $this->server($short);
        $whole = $request->validate(['whole' => ['required', 'boolean']])['whole'];
        if (($why = Show::whyNot($server)) !== null) {
            return new JsonResponse(['message' => $why, 'errors' => [['code' => 'scanner', 'status' => '409', 'detail' => $why]]], 409);
        }

        return new JsonResponse(Show::look(Plan::ask($server, 'button', (bool) $whole, $request->user())), 202);
    }

    /** Every server that can be looked at, one after the other. */
    public function all(Request $request): JsonResponse
    {
        $count = 0;
        foreach (Server::query()->with(['node', 'transfer'])->whereNull('status')->lazyById(200) as $server) {
            if (Plan::can($server)) {
                Plan::ask($server, 'button', false, $request->user());
                $count++;
            }
        }

        return new JsonResponse(['count' => $count], 202);
    }

    public function act(Request $request, string $short, int $find, string $what): JsonResponse
    {
        $server = $this->server($short);
        $one = Find::query()->where('server_id', $server->id)->findOrFail($find);
        $user = $request->user();
        match ($what) {
            'away' => Acts::away($server, $one, $user),
            'back' => Acts::back($server, $one, $user),
            'delete' => Acts::delete($server, $one, $user),
            'fine' => Acts::fine($server, $one, $user, false),
            'fine-everywhere' => Acts::fine($server, $one, $user, true),
            'not-fine' => Acts::notFine($server, $one, true),
        };

        return $this->finds($server->uuidShort);
    }

    /** What was put aside on all servers, to bring it back or delete it before Scanner is removed. */
    public function aside(): JsonResponse
    {
        return new JsonResponse(Aside::count());
    }

    public function asideAll(Request $request, string $what): JsonResponse
    {
        return new JsonResponse(Aside::all($what === 'back', $request->user()));
    }

    public function rules(): JsonResponse
    {
        $off = Options::off();

        return new JsonResponse([
            'rules' => array_map(fn (string $one): array => ['id' => $one, 'on' => ! in_array($one, $off, true)], Inspector::RULES),
            'own' => Rules::all(),
            'lists' => DB::table('scanner_lists')->orderBy('id')->get()->map(fn (object $one): array => ['id' => $one->id, 'name' => $one->name, 'about' => $one->about, 'host' => $one->address === null ? null : (string) rescue(fn () => parse_url((string) decrypt($one->address), PHP_URL_HOST), '', false), 'on' => (bool) $one->on, 'sums' => $one->sums, 'problem' => $one->problem, 'read' => $one->read_at === null ? null : now()->parse($one->read_at)->toAtomString()]),
            'ours' => array_map(fn (array $one): array => ['id' => $one['id'], 'name' => $one['name'], 'source' => $one['source'], 'licence' => $one['licence'], 'sums' => count($one['sums'])], Lists::ours()),
        ]);
    }

    public function toggle(Request $request, string $rule): JsonResponse
    {
        abort_unless(in_array($rule, Inspector::RULES, true), 404);
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];
        $off = array_diff(Options::off(), [$rule]);
        Options::setOff($on ? $off : [...$off, $rule]);
        $on || Rules::forget($rule);
        Activity::event('admin:scanner.rule')->property(['rule' => $rule, 'on' => (bool) $on])->log();

        return $this->rules();
    }

    public function saveRule(Request $request, ?int $rule = null): JsonResponse
    {
        Rules::save($rule, $request->all());
        Activity::event('admin:scanner.own')->property('name', (string) $request->input('name'))->log();

        return $this->rules();
    }

    public function deleteRule(int $rule): JsonResponse
    {
        Rules::delete($rule);
        Activity::event('admin:scanner.own_gone')->log();

        return $this->rules();
    }

    /** A list is a text that is kept, or an address that is asked once a day. */
    public function addList(Request $request): JsonResponse
    {
        $in = $request->validate(['name' => ['required', 'string', 'max:80'], 'about' => ['nullable', 'string', 'max:300'], 'address' => ['nullable', 'string', 'max:2000', 'required_without:text'], 'text' => ['nullable', 'string', 'max:20000000']], Rules::says());
        if (DB::table('scanner_lists')->count() >= 20) {
            throw new Refused('many_lists', field: 'name');
        }
        $address = ($in['address'] ?? '') === '' ? null : trim($in['address']);
        if ($address !== null) {
            try {
                Outside::to($address);
            } catch (Throwable) {
                throw new Refused('address', field: 'address');
            }
        }
        $sums = $address === null ? rescue(fn (): array => Lists::sums((string) $in['text']), [], false) : [];
        if ($address === null && $sums === []) {
            throw new Refused('no_sums', field: 'text');
        }
        $id = (int) DB::table('scanner_lists')->insertGetId(['name' => trim($in['name']), 'about' => $in['about'] ?? null, 'address' => $address === null ? null : encrypt($address), 'created_at' => now(), 'updated_at' => now()]);
        $address === null ? Lists::fill($id, $sums) : Later::run(Lists::class, 'fetch', [$id]);
        Activity::event('admin:scanner.list')->property('name', $in['name'])->log();

        return $this->rules();
    }

    public function changeList(Request $request, int $list): JsonResponse
    {
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];
        abort_unless(DB::table('scanner_lists')->where('id', $list)->exists(), 404);
        DB::table('scanner_lists')->where('id', $list)->update(['on' => $on, 'updated_at' => now()]);

        return $this->rules();
    }

    public function renewList(int $list): JsonResponse
    {
        abort_unless(DB::table('scanner_lists')->where('id', $list)->whereNotNull('address')->exists(), 404);
        Later::run(Lists::class, 'fetch', [$list]);

        return $this->rules();
    }

    public function deleteList(int $list): JsonResponse
    {
        abort_if(DB::table('scanner_lists')->where('id', $list)->delete() === 0, 404);

        return $this->rules();
    }

    public function fine(): JsonResponse
    {
        $names = fn (?int $id, string $model, string $field) => $id === null ? null : $model::query()->whereKey($id)->value($field);

        return new JsonResponse(['fine' => DB::table('scanner_fine')->orderByDesc('id')->limit(500)->get()->map(fn (object $one): array => [
            'id' => $one->id, 'server' => $names($one->server_id, Server::class, 'name'), 'path' => $one->path, 'rule' => str_starts_with($one->rule, 'own:') ? 'own' : $one->rule,
            'by' => $names($one->user_id, \Pterodactyl\Models\User::class, 'username'), 'at' => now()->parse($one->created_at)->toAtomString(),
        ])]);
    }

    public function deleteFine(int $fine): JsonResponse
    {
        $one = DB::table('scanner_fine')->find($fine);
        abort_if($one === null, 404);
        DB::table('scanner_fine')->where('id', $fine)->delete();
        Finds::settle(Find::query()->where('sum', $one->sum)->where('rule', $one->rule));

        return $this->fine();
    }

    public function history(Request $request): JsonResponse
    {
        $page = Look::query()->with(['server', 'user'])->whereNotIn('status', Look::OPEN)->latest('id')->paginate(self::PAGE);

        return new JsonResponse(['looks' => $page->map(fn (Look $one): array => Show::look($one) + ['server' => $one->server?->name, 'server_id' => $one->server?->uuidShort]), 'page' => $page->currentPage(), 'pages' => $page->lastPage()]);
    }

    private function server(string $id): Server
    {
        abort_unless(Str::isMatch('/^[0-9a-f]{8}$/', $id), 404);

        return Server::query()->with(['node', 'egg', 'transfer'])->where('uuidShort', $id)->firstOrFail();
    }
}
