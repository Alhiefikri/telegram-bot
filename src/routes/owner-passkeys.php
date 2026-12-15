<?php

use App\Http\Controllers\Admin\AdminOwnerPasskeyController;
use Illuminate\Support\Facades\Route;

Route::middleware('admin.store-balance-owner')->controller(AdminOwnerPasskeyController::class)->group(function (): void {
    Route::prefix('owner-passkeys')->name('owner-passkeys.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('enrollment/options', 'enrollmentOptions')
            ->middleware('throttle:5,1,owner-passkey-password:')->name('enrollment.options');
        Route::post('enrollment', 'enroll')
            ->middleware('throttle:8,1,owner-passkey-enrollment:')->name('enrollment.store');
        Route::delete('{credential}', 'destroy')->whereNumber('credential')
            ->middleware('throttle:5,1,owner-passkey-password:')->name('destroy');
    });
    Route::post('store-balance/adjustments/previews/{adjustment}/passkey-options', 'adjustmentOptions')
        ->whereUuid('adjustment')->middleware('throttle:12,1,owner-passkey-options:')
        ->name('store-balance.adjustments.previews.passkey-options');
});
