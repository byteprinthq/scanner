<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Console\Command;
use Node\Program;
use Pterodactyl\Models\Server;
use Throwable;

final class BringBackCommand extends Command
{
    protected $signature = 'scanner:bring-back {server? : The short id from the address of the server. Without it: only say what lies where}';

    protected $description = 'Brings back the files that were put aside on a server. Meant for the time before Scanner is removed';

    public function handle(): int
    {
        $id = $this->argument('server');
        $left = 0;
        foreach (Server::query()->with('node')->when($id !== null, fn ($query) => $query->where('uuidShort', $id))->lazyById(100) as $server) {
            $program = Program::of($server);
            if (! $program->can('scan')) {
                continue;
            }
            try {
                foreach ($program->away() as $file) {
                    if ($id === null) {
                        $this->line("$server->uuidShort $server->name: {$file['path']}");
                        $left++;

                        continue;
                    }
                    try {
                        $program->bringBack($file['id']);
                        Models\Find::query()->where('server_id', $server->id)->where('away_id', $file['id'])->update(['state' => 'open', 'away_id' => null, 'done_at' => null]);
                        Plan::can($server) && Plan::ask($server, 'change', false);
                        $this->line("{$file['path']} is back");
                    } catch (Throwable $problem) {
                        $this->warn("{$file['path']}: {$problem->getMessage()}");
                        $left++;
                    }
                }
            } catch (Throwable $problem) {
                $this->warn("$server->name: {$problem->getMessage()}");
                $left++;
            }
        }
        $this->info($id === null ? "$left put aside" : "$left could not be brought back");

        return $id !== null && $left > 0 ? self::FAILURE : self::SUCCESS;
    }
}
