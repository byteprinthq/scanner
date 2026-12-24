<?php

declare(strict_types=1);

namespace Scanner;

use Closure;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Work for the queue. The queue only holds names and numbers, no object of this extension: when it is switched off or removed meanwhile, the work
 * ends without a word instead of failing.
 */
final class Later
{
    /** @param list<mixed> $with */
    public static function run(string $class, string $method, array $with, int $seconds = 0): void
    {
        $work = static function () use ($class, $method, $with): void {
            if (! class_exists($class)) {
                return;
            }
            try {
                $class::$method(...$with);
            } catch (Throwable $problem) {
                // Removed while it ran.
                if (Schema::hasTable('scanner_looks')) {
                    throw $problem;
                }
            }
        };
        // Without a class around it, which the queue would look for.
        dispatch(Closure::bind($work, null, null))->onQueue('low')->delay($seconds);
    }
}
