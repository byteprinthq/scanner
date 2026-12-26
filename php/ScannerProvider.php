<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Translation\FileLoader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Pterodactyl\Events\Extensions\ExtensionRemoving;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class ScannerProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-scanner::settings.$key");
        $this->registerPermissions($say('rights'), ['view' => $say('right_view'), 'scan' => $say('right_scan'), 'act' => $say('right_act')]);
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), Options::form()));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // The menu of every server asks this: it goes along with the panel's own answer.
        Along::with($this->id(), ServerController::counts(...));
        $this->registerCommands([BringBackCommand::class]);
        $this->listenToServerOperations(function (OperationCompleted $event): void {
            if ($event->successful && in_array($event->operation, ['install', 'reinstall', 'transfer'], true)) {
                Plan::installed($event->serverUuid);
            }
        });
        Event::listen(function (ExtensionRemoving $event): void {
            if ($event->manifest->id === $this->id()) {
                // Nothing stays on the panel, and no test archive on a server.
                rescue(Proof::removeAll(...));
                rescue(fn () => $this->app->make('migrator')->reset([$this->extensionPath('database', 'migrations')]));
                Cache::forget('scanner:read');
                Cache::forget('scanner:told');
            }
        });
        $this->registerSchedule(function (Schedule $schedule): void {
            // Each job asks one small question first: a panel that does not use Scanner runs nothing.
            $schedule->call(fn () => Round::dispatch('tick'))->everyMinute()->name('scanner:plan')->withoutOverlapping(5)->when(Plan::waits(...));
            $schedule->call(fn () => Round::dispatch('use'))->everyTenMinutes()->name('scanner:use')->withoutOverlapping(9)->when(Plan::waits(...));
            $schedule->call(Lists::renew(...))->dailyAt('01:20')->name('scanner:lists')->withoutOverlapping(60)->when(Lists::waits(...));
            $schedule->call(Plan::tidy(...))->dailyAt('04:35')->name('scanner:tidy')->withoutOverlapping(60)->when(Plan::keeps(...));
        });
    }
}
