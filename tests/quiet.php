<?php

// What runs on the schedule of the panel, and when: nothing while the extension is not set up, the right minute once it is.
// Everything happens inside one database transaction that is taken back at the end, on a test panel with the extension installed.
// Never point it at a panel people use: the queue and the mails are stand-ins, the rows are not touched for good.
declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as Job;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use Node\Link;
use Node\Program;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Scanner\Lists;
use Scanner\Models\Find;
use Scanner\Models\Look;
use Scanner\Plan;
use Scanner\Round;

const PREFIX = 'scanner:';

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Starts the console of the panel, which is where extensions hand in their jobs.
$app->make(Kernel::class)->all();
Queue::fake();
Notification::fake();

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$job = fn (string $name): Job => collect($app->make(Schedule::class)->events())->first(fn (Job $one): bool => $one->description === $name)
    ?? throw new RuntimeException("no job $name");
$at = function (string $time): void {
    Carbon::setTestNow(Carbon::parse($time, 'UTC'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse($time, 'UTC'));
};
// What the schedule would do at this time: the jobs whose minute it is and whose question is answered with yes.
$runs = function (string $time) use ($app, $at): array {
    $at($time);
    $names = collect($app->make(Schedule::class)->events())->filter(fn (Job $one): bool => str_starts_with((string) $one->description, PREFIX) && $one->isDue($app) && $one->filtersPass($app))
        ->map(fn (Job $one): string => substr((string) $one->description, strlen(PREFIX)))->sort()->values()->all();
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();

    return $names;
};
$times = ['2026-12-27 00:00:00', '2026-12-27 01:20:00', '2026-12-27 03:47:00', '2026-12-27 04:20:00', '2026-12-27 04:35:00', '2026-12-27 12:00:00', '2026-12-27 12:01:00', '2026-12-27 12:23:00', '2026-12-27 12:47:00'];
$word = strtolower(Str::random(8));

DB::beginTransaction();
try {
    $server = Server::query()->firstOrFail();
    // The stand-in queue still takes the lock that keeps a job from being twice in it.
    $release = function (): void {
        foreach (['tick', 'use'] as $what) {
            (new UniqueLock(Cache::store()))->release(new Round($what));
        }
    };
    $release();
    foreach (Node::query()->get() as $node) {
        (new Link($node))->cut();
    }
    foreach (['scanner_looks', 'scanner_finds', 'scanner_lists', 'scanner_servers'] as $table) {
        DB::table($table)->delete();
    }
    Cache::put('scanner:read', 1, 600);
    foreach ($times as $time) {
        $is("nothing set up, $time", [], $runs($time));
    }
    $is('the place in the activity log is let go', false, Cache::has('scanner:read'));

    (new Link($server->node))->make('pin', 9999, '1.3.3', 'amd64');
    $is('with the program, any minute', ['plan'], $runs('2026-12-27 12:01:00'));
    $is('with the program, every ten minutes', ['plan', 'use'], $runs('2026-12-27 12:00:00'));
    $is('nothing to tidy yet', ['plan'], $runs('2026-12-27 04:35:00'));
    $is('no list yet', ['plan', 'use'], $runs('2026-12-27 01:20:00'));

    $list = fn (bool $on, ?string $address): int => (int) DB::table('scanner_lists')->insertGetId(['name' => "quiet $word", 'on' => $on, 'address' => $address, 'created_at' => now(), 'updated_at' => now()]);
    $list(false, encrypt('https://example.test/off.txt'));
    $list(true, null);
    $is('a list that is off and one without an address are nothing to read', ['plan', 'use'], $runs('2026-12-27 01:20:00'));
    $list(true, encrypt('https://example.test/a.txt'));
    $list(true, encrypt('https://example.test/b.txt'));
    $is('lists with an address are read at their minute', ['lists', 'plan', 'use'], $runs('2026-12-27 01:20:00'));
    $is('and at no other', ['plan'], $runs('2026-12-27 01:21:00'));
    Lists::renew();
    $is('each list is handed to the queue', 2, Queue::pushed(Round::class)->count());

    // A look that waits, and two that a stopped worker left behind.
    $look = fn (string $status, string $touched): Look => Look::query()->create(['server_id' => $server->id, 'node_id' => $server->node_id, 'why' => 'button', 'status' => $status, 'step' => 'listing', 'tries' => 9, 'created_at' => now(), 'touched_at' => $touched]);
    $left = [$look('running', now()->subHour()->toDateTimeString()), $look('running', now()->subHour()->toDateTimeString())];
    (new Link($server->node))->cut();
    $is('the program is gone but a look is open: it is brought to an end', ['plan'], $runs('2026-12-27 12:01:00'));
    $is('a look has a history to tidy', ['plan', 'tidy'], $runs('2026-12-27 04:35:00'));
    $release();
    $before = Queue::pushed(Round::class)->count();
    $job('scanner:plan')->run($app);
    $job('scanner:plan')->run($app);
    $is('the schedule only asks for the work, once', $before + 1, Queue::pushed(Round::class)->count());
    (new Round('tick'))->handle();
    $is('both that were left behind are ended', ['failed', 'failed'], array_map(fn (Look $one): string => $one->fresh()->status, $left));
    $is('after that nothing runs again', [], $runs('2026-12-27 12:01:00'));

    // A node that does not answer: an address nothing answers on.
    (new Link($server->node))->make('pin', 9999, '1.3.3', 'amd64');
    DB::table('nodes')->where('id', $server->node_id)->update(['fqdn' => '10.255.255.1']);
    $forget = function () use ($server): void {
        Cache::forget("scanner:silent:$server->node_id");
        Cache::forget((new ReflectionMethod(Program::class, 'cacheKey'))->invoke(Program::of($server->fresh())));
    };
    $forget();
    DB::table('scanner_servers')->upsert(['server_id' => $server->id, 'due_at' => now()->subMinute(), 'due_why' => 'change'], ['server_id'], ['due_at', 'due_why']);
    $release();
    $took = function (callable $work): float {
        $start = microtime(true);
        $work();

        return microtime(true) - $start;
    };
    $is('the schedule does not wait for the node', true, $took(fn () => $job('scanner:plan')->run($app)) < 1);
    $first = $took(fn () => (new Round('tick'))->handle());
    $is('the work waits once, not long', true, $first < 25);
    $is('the node is left out', true, Round::leftOut($server->node_id));
    $is('and what waits for it is kept', true, DB::table('scanner_servers')->where('server_id', $server->id)->value('due_at') !== null);
    $is('the next minute does not ask it again', true, $took(fn () => (new Round('tick'))->handle()) < 3);
    $forget();
    Cache::forget('scanner:use:next');
    $is('the round about usage waits once too', true, $took(fn () => (new Round('use'))->handle()) < 25);
    $is('and leaves it out', true, Round::leftOut($server->node_id));
    echo 'first tick with a silent node: ', round($first, 1), " s\n";
    $forget();
    $release();
} finally {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}
echo "$asked checked, ", $wrong === 0 ? 'all right' : "$wrong wrong", "\n";
exit($wrong === 0 ? 0 : 1);
