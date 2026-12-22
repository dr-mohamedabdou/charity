<?php

use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\Beneficiaries\BeneficiaryContactController;
use App\Http\Controllers\Beneficiaries\BeneficiaryController;
use App\Http\Controllers\Beneficiaries\FamilyController;
use App\Http\Controllers\Beneficiaries\FamilyMembershipController;
use Illuminate\Support\Facades\Route;

// Every tenant-facing route needs 'tenant'. Protected ones also need 'auth' and
// 'auth.session', which ends sessions opened before a password change.
Route::middleware('tenant')->group(function () {
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:login')->name('login');

    Route::middleware(['auth', 'auth.session'])->group(function () {
        Route::get('/me', [SessionController::class, 'show']);
        Route::post('/logout', [SessionController::class, 'destroy']);

        // Reads are authorized here. Every change is authorized by its service.
        Route::controller(FamilyController::class)->prefix('/families')->group(function () {
            Route::get('/', 'index')->middleware('can:families.view');
            Route::post('/', 'store');
            Route::get('/{family}', 'show')->middleware('can:families.view,family');
            Route::patch('/{family}', 'update');
            Route::post('/{family}/move', 'move');
            Route::post('/{family}/archive', 'archive');
            Route::post('/{family}/restore', 'restore');
        });

        Route::controller(BeneficiaryController::class)->prefix('/beneficiaries')->group(function () {
            Route::get('/', 'index')->middleware('can:beneficiaries.view');
            Route::post('/', 'store');
            Route::post('/lookup', 'lookup')->middleware(['can:beneficiaries.view', 'can:beneficiaries.view_sensitive']);
            Route::get('/{beneficiary}', 'show')->middleware('can:beneficiaries.view,beneficiary');
            Route::patch('/{beneficiary}', 'update');
            Route::post('/{beneficiary}/archive', 'archive');
            Route::post('/{beneficiary}/restore', 'restore');
        });

        Route::controller(FamilyMembershipController::class)->scopeBindings()->group(function () {
            Route::middleware(['can:families.view,family', 'can:beneficiaries.view'])->group(function () {
                Route::get('/families/{family}/members', 'members');
                Route::get('/families/{family}/membership-history', 'familyHistory');
            });
            Route::get('/beneficiaries/{beneficiary}/membership-history', 'beneficiaryHistory')
                ->middleware(['can:beneficiaries.view,beneficiary', 'can:families.view']);

            Route::post('/families/{family}/members', 'assign');
            Route::patch('/families/{family}/members/{membership}', 'update');
            Route::put('/families/{family}/head', 'changeHead');
            Route::post('/beneficiaries/{beneficiary}/end-membership', 'end');
            Route::post('/beneficiaries/{beneficiary}/transfer', 'transfer');
        });

        Route::controller(BeneficiaryContactController::class)->prefix('/beneficiaries/{beneficiary}/contacts')->scopeBindings()->group(function () {
            Route::get('/', 'index')->middleware('can:beneficiary_contacts.view,beneficiary');
            Route::post('/', 'store');
            Route::patch('/{contact}', 'update');
            Route::delete('/{contact}', 'destroy');
        });
    });
});
