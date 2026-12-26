<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * What the schedule of the panel only asks for, because it asks nodes or an address outside: it runs in the queue, one of each kind at a
 * time, so that a node that is slow holds up no schedule of any server.
 */
final class Round implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds after which no further node is asked. What is left comes the next time. */
    private const int SECONDS = 25;

    /** Seconds a node that did not answer is left alone. */
    private const int REST = 300;

    public int $tries = 1;

    public int $timeout = 55;

    public int $uniqueFor = 120;

    /** @param 'tick'|'use'|'list' $what */
    public function __construct(public readonly string $what, public readonly int $list = 0)
    {
        $this->onQueue('low');
    }

    public function uniqueId(): string
    {
        return "$this->what:$this->list";
    }

    public function handle(): void
    {
        $until = microtime(true) + self::SECONDS;
        match ($this->what) {
            'tick' => Plan::tick($until),
            'use' => Usage::look($until),
            default => Lists::fetch($this->list),
        };
    }

    public static function leaveOut(int $node): void
    {
        Cache::put("scanner:silent:$node", true, self::REST);
    }

    public static function leftOut(int $node): bool
    {
        return Cache::has("scanner:silent:$node");
    }
}
