<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Scanner\ServerController;
use Scanner\Speak;

// /api/client/servers/{server}/extensions/scanner. The panel lets every person of a server through: each action checks its own right.
Route::middleware(Speak::class)->group(function (): void {
    Route::get('/', [ServerController::class, 'page']);
    Route::get('/count', [ServerController::class, 'count']);
    Route::get('/advice', [ServerController::class, 'advice']);
    Route::post('/look', [ServerController::class, 'look']);
    foreach (['away' => 'away', 'back' => 'back', 'delete' => 'delete', 'fine' => 'fine', 'not-fine' => 'notFine'] as $path => $action) {
        Route::post("/finds/{find}/$path", [ServerController::class, $action])->whereNumber('find');
    }
});
