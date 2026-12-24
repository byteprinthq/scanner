<?php

// With Plans and without: docker cp . <panel>:/tmp/wire-scanner && docker exec <panel> php /tmp/wire-scanner/tests/plans.php
// On the first server of the panel. Where the extension is not installed its tables are made for the test and dropped again.
// The node is pretended (a stand-in for Node\Program), and nothing reaches the queue.
declare(strict_types=1);

namespace Node {
    final class Program
    {
        public static function of(mixed $server): self
        {
            return new self;
        }

        public function can(string $what): bool
        {
            return true;
        }

        public function whyNot(string $what): ?string
        {
            return null;
        }
    }
}

namespace {
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Queue;
    use Illuminate\Support\Facades\Schema;
    use Plans\Plans;
    use Pterodactyl\Models\Server;
    use Scanner\Allowed;
    use Scanner\Models\Look;
    use Scanner\Plan;
    use Scanner\ServerController;
    use Symfony\Component\HttpKernel\Exception\HttpException;

    require __DIR__.'/stand.php';

    $made = ! Schema::hasTable('scanner_looks');
    if ($made) {
        $migrations = array_map(fn (string $file): object => require $file, glob(__DIR__.'/../database/migrations/*.php'));
        array_walk($migrations, fn (object $one) => $one->up());
    }
    Queue::fake();
    $server = Server::query()->orderBy('id')->firstOrFail();
    $user = $server->user;
    auth()->setUser($user);
    $request = function (array $body = []) use ($user): Request {
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body));
        $request->setUserResolver(fn () => $user);
        app()->instance('request', $request);

        return $request;
    };
    $page = fn (): bool => app(ServerController::class)->page($request(), $server)->getData(true)['can']['scan'];
    $press = function () use ($request, $server): int {
        try {
            return app(ServerController::class)->look($request(['whole' => false]), $server)->getStatusCode();
        } catch (HttpException $refused) {
            return $refused->getStatusCode();
        }
    };
    $due = fn () => DB::table('scanner_servers')->upsert(['server_id' => $server->id, 'due_at' => now()->subMinute(), 'due_why' => 'change'], ['server_id'], ['due_at', 'due_why']);
    $looks = fn () => Look::query()->where('server_id', $server->id)->count();
    $start = fn () => (new ReflectionMethod(Plan::class, 'start'))->invoke(null);

    DB::beginTransaction();
    try {
        Look::query()->where('server_id', $server->id)->delete();
        DB::table('scanner_servers')->delete();

        Plans::$open = false;
        Plans::$limits = ['check' => false];
        installed(false);
        is('without Plans: open, the button is there', [true, true], [Allowed::open($server), $page()]);

        installed(true);
        Plans::$limits = [];
        Plans::$open = true;
        is('plan defaults change nothing', true, $page());
        Plans::$limits = ['check' => false];
        is('no button', false, $page());
        is('and the press is refused', 403, $press());
        is('nothing was asked for', 0, $looks());
        $due();
        $start();
        is('a check after changes starts all the same', 1, $looks());

        Look::query()->where('server_id', $server->id)->delete();
        Plans::$open = false;
        Plans::$limits = [];
        $due();
        $start();
        is('closed: no check starts by itself', [0, null], [$looks(), DB::table('scanner_servers')->where('server_id', $server->id)->value('due_at')]);
    } finally {
        DB::rollBack();
        if ($made) {
            foreach (array_reverse($migrations) as $one) {
            $one->down();
        }
        }
    }
    done();
}
