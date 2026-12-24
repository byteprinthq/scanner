<?php

// False alarms: reads every file below a folder (well-known plugins and mods) and says what it would report.
// php tests/honest.php <folder>
declare(strict_types=1);

spl_autoload_register(fn (string $class) => @include dirname(__DIR__).'/php/'.str_replace(['Scanner\\', '\\'], ['', '/'], $class).'.php');

$files = $alarms = $cut = 0;
$slowest = [0.0, ''];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1], FilesystemIterator::SKIP_DOTS)) as $file) {
    $inspector = new Scanner\Inspector;
    $from = microtime(true);
    $hits = $inspector->look((string) $file, 'plugins/'.$file->getFilename(), true);
    $slowest = max($slowest, [microtime(true) - $from, $file->getFilename()]);
    $files++;
    $cut += (int) $inspector->cut;
    foreach ($hits as $hit) {
        $alarms++;
        echo "$hit->level $hit->rule {$file->getFilename()} $hit->inside: $hit->proof\n";
    }
}
printf("%d files, %d alarms, %d not read to the end, slowest %.1f s (%s), %d MB of memory\n", $files, $alarms, $cut, $slowest[0], $slowest[1], memory_get_peak_usage() >> 20);
