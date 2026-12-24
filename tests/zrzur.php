<?php

// With a stand-in for Zrzur Bot (the real one: tests/bot.php). No mail leaves and nothing is kept.
// docker cp . <panel>:/tmp/wire-scanner && docker exec <panel> php /tmp/wire-scanner/tests/zrzur.php   (the extension has to be installed)
declare(strict_types=1);

namespace Scanner {
    final class Zrzur
    {
        /** @var list<array{int, string, array<string, string|int>}> */
        public static array $told = [];

        public static bool $takes = true;

        public static function person(mixed $user, string $kind, array $words, ?string $url = null, array $actions = []): bool
        {
            self::$told[] = [$user->id, $kind, $words];

            return self::$takes;
        }
    }
}

namespace {
    use Illuminate\Support\Facades\Notification;
    use Pterodactyl\Models\Server;
    use Scanner\Letter;
    use Scanner\Tell;
    use Scanner\Zrzur;

    require __DIR__.'/stand.php';

    Notification::fake();
    installed(false);
    $user = Server::query()->orderBy('id')->firstOrFail()->user;
    $finds = [['server' => 'wire server', 'rule' => 'own:1', 'level' => 'sure', 'path' => 'plugins/wire-secret.jar', 'name' => 'wire rule']];
    Tell::mail($user->id, false, $finds, 2, url('/'));
    is('the bot gets the server and the number, nothing else', [[$user->id, 'found', ['server' => 'wire server', 'count' => 3]]], Zrzur::$told);
    is('no mail of our own', 0, count(Notification::sentNotifications()));
    Zrzur::$takes = false;
    Tell::mail($user->id, false, $finds, 0, url('/'));
    is('the bot says no: by mail', 2, count(Zrzur::$told));
    is('the mail went', 1, Notification::sent($user, Letter::class)->count());
    done();
}
