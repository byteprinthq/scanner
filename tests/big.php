<?php

// A folder with 20,000 empty files, read by the real queue worker of the panel at 128 MB. It makes the folder on the first server of the panel
// and takes it away again. docker cp the extension to the panel, then: php tests/big.php
declare(strict_types=1);

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;

$server = Server::query()->whereNull('status')->orderBy('id')->firstOrFail();
$files = Daemon::server($server)->files();
$folder = 'wirebig'.bin2hex(random_bytes(3));
$zip = tempnam('/tmp', 'big');
$archive = new ZipArchive();
$archive->open($zip, ZipArchive::OVERWRITE);
for ($n = 0; $n < 20_000; $n++) {
    $archive->addFromString(sprintf('%s/player-%05d.dat', $folder, $n), '');
}
$archive->close();
$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
try {
    $files->putContent("$folder.zip", (string) file_get_contents($zip));
    $files->decompressFile('/', "$folder.zip");
    $files->deleteFiles('/', ["$folder.zip"]);
    $key = "wire-big:$folder";
    $id = $server->id;
    dispatch(function () use ($key, $id, $folder): void {
        ini_set('memory_limit', '128M');
        memory_reset_peak_usage();
        $server = Pterodactyl\Models\Server::query()->findOrFail($id);
        $count = (new Scanner\Files($server))->about($folder.'/player-19999.dat') === null ? 0 : 1;
        Illuminate\Support\Facades\Cache::put($key, [$count, memory_get_peak_usage(true)], 600);
    })->onQueue('standard');
    for ($n = 0; $n < 180 && Cache::get($key) === null; $n++) {
        sleep(1);
    }
    [$count, $peak] = Cache::get($key) ?? [null, null];
    $is('the worker read the folder', 1, $count);
    $is('within its 128 MB', true, $peak !== null && $peak < 128 * 1024 * 1024);
    echo 'peak of the worker: ', $peak === null ? 'unknown' : round($peak / 1048576).' MB', "\n";
    Cache::forget($key);
} finally {
    @unlink($zip);
    rescue(fn () => $files->deleteFiles('/', [$folder, "$folder.zip"]));
}
echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
