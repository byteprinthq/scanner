<?php

// With the real Zrzur Bot: what it takes into its queue and how it words it. Everything is rolled back.
// docker cp . <panel>:/tmp/wire-scanner && docker exec <panel> php /tmp/wire-scanner/tests/bot.php   (Scanner and Zrzur Bot installed and set up)
declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Pterodactyl\Models\Server;
use Scanner\Zrzur;
use ZrzurBot\Entry;
use ZrzurBot\Link;
use ZrzurBot\Prefs;
use ZrzurBot\ToPerson;

require __DIR__.'/stand.php';

Queue::fake();
$user = Server::query()->orderBy('id')->firstOrFail()->user;
$url = url('/');
// Whether it answers "do not mail": false for a kind that was mailed before.
$answers = ['found' => false];
config(['cache.default' => 'array']);
DB::beginTransaction();
try {
    installed(false);
    // A bot that was never set up takes nothing. Made-up sign-in values for the time of this test, rolled back with the rest.
    if (! ZrzurBot\Bot::ready()) {
        foreach (['token' => 'wire-test-token', 'bot_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA'] as $key => $value) {
            ZrzurBot\Bot::settings()->set($key, $value);
        }
    }
    Link::query()->where('user_id', $user->id)->delete();
    Prefs::query()->whereKey($user->id)->delete();
    Link::query()->forceCreate(['user_id' => $user->id, 'zrzur_id' => '01WIRE0000000000000000TEST', 'name' => 'wire']);
    Prefs::query()->forceCreate(['user_id' => $user->id, 'chosen_at' => now(), 'choices' => ['scanner.found' => ['zrzur' => true]]]);
    Entry::query()->where('user_id', $user->id)->delete();
    foreach (['found' => ['server' => 'wire server', 'count' => 2]] as $kind => $words) {
        is("$kind is taken", $answers[$kind], Zrzur::person($user, $kind, $words, $url));
        $entry = Entry::query()->where('user_id', $user->id)->where('event', "scanner.$kind")->first();
        foreach (['en', 'ar', 'zh-Hans'] as $language) {
            $text = $entry === null ? '' : ToPerson::message($entry, $language)['content'];
            is("$kind has its words in $language", true, str_contains($text, 'wire server') && ! str_contains($text, ':server'));
        }
    }
} finally {
    DB::rollBack();
}
done();
