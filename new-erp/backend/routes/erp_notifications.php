<?php

use App\Http\Controllers\Api\V1\Erp\NotificationController;
use App\Http\Middleware\EnsureErpAuthenticated;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/erp/notifications')->controller(NotificationController::class)->group(function () {
    Route::get('summary', 'summary');
    Route::get('/', 'index');
    Route::post('{id}/read', 'markRead')->where('id', '[1-9][0-9]{0,17}');
    Route::post('read-all', 'markAllRead');
});

Route::get('v1/erp/public/screen-notices/{screenKey}', [NotificationController::class, 'publicScreenNotices'])
    ->withoutMiddleware(EnsureErpAuthenticated::class);
