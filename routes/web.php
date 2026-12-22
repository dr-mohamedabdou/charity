<?php

use App\Http\Controllers\Auth\SessionController;
use Illuminate\Support\Facades\Route;

// Every tenant-facing route needs 'tenant'. Protected ones also need 'auth' and
// 'auth.session', which ends sessions opened before a password change.
Route::middleware('tenant')->group(function () {
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:login')->name('login');

    Route::middleware(['auth', 'auth.session'])->group(function () {
        Route::get('/me', [SessionController::class, 'show']);
        Route::post('/logout', [SessionController::class, 'destroy']);
    });
});
