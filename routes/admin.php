<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Scanner\OwnerController;
use Scanner\Speak;

// /api/admin/extensions/scanner. Only administrators get here.
// Not {server}: the panel gives that name a meaning of its own for people.
Route::middleware(Speak::class)->group(function (): void {
    Route::get('/servers', [OwnerController::class, 'servers']);
    Route::post('/servers/look', [OwnerController::class, 'all']);
    Route::get('/servers/{short}/finds', [OwnerController::class, 'finds']);
    Route::post('/servers/{short}/look', [OwnerController::class, 'look']);
    Route::post('/servers/{short}/finds/{find}/{what}', [OwnerController::class, 'act'])->whereNumber('find')->whereIn('what', ['away', 'back', 'delete', 'fine', 'fine-everywhere', 'not-fine']);
    Route::get('/aside', [OwnerController::class, 'aside']);
    Route::post('/aside/{what}', [OwnerController::class, 'asideAll'])->whereIn('what', ['back', 'delete']);
    Route::get('/rules', [OwnerController::class, 'rules']);
    Route::put('/rules/{rule}', [OwnerController::class, 'toggle'])->where('rule', '[a-z_]+');
    Route::post('/own', [OwnerController::class, 'saveRule']);
    Route::put('/own/{rule}', [OwnerController::class, 'saveRule'])->whereNumber('rule');
    Route::delete('/own/{rule}', [OwnerController::class, 'deleteRule'])->whereNumber('rule');
    Route::post('/lists', [OwnerController::class, 'addList']);
    Route::put('/lists/{list}', [OwnerController::class, 'changeList'])->whereNumber('list');
    Route::post('/lists/{list}/renew', [OwnerController::class, 'renewList'])->whereNumber('list');
    Route::delete('/lists/{list}', [OwnerController::class, 'deleteList'])->whereNumber('list');
    Route::get('/fine', [OwnerController::class, 'fine']);
    Route::delete('/fine/{fine}', [OwnerController::class, 'deleteFine'])->whereNumber('fine');
    Route::get('/history', [OwnerController::class, 'history']);
});
