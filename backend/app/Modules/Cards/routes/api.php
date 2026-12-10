<?php

use App\Modules\Cards\Http\AdminCardsController;
use App\Modules\Cards\Http\CardController;
use App\Modules\Cards\Http\IssuerWebhookController;
use App\Modules\Identity\Permissions;
use Illuminate\Support\Facades\Route;

Route::prefix('cards')->name('v1.cards.')->middleware(['auth:sanctum', 'active', 'phone.verified', 'throttle:money'])->group(function () {
    Route::get('/', [CardController::class, 'index'])->name('index');
    Route::post('/', [CardController::class, 'store'])->name('store');
    Route::post('{card}/status', [CardController::class, 'status'])->name('status');
    Route::get('{card}/transactions', [CardController::class, 'transactions'])->name('transactions');
});

// The issuer partner (signed requests, no user token).
Route::post('card-issuer/events', IssuerWebhookController::class)->withoutMiddleware('throttle:api')->name('v1.card-issuer.events');

Route::prefix('admin/cards')->name('v1.admin.cards.')->middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/', [AdminCardsController::class, 'index'])->middleware('permission:'.Permissions::USERS_VIEW)->name('index');
    Route::post('{card}/status', [AdminCardsController::class, 'status'])->middleware('permission:'.Permissions::ACCOUNTS_FREEZE)->name('status');
});
