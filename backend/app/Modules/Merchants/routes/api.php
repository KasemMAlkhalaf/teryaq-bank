<?php

use App\Modules\Identity\Permissions;
use App\Modules\Merchants\Http\AdminMerchantsController;
use App\Modules\Merchants\Http\MandateController;
use App\Modules\Merchants\Http\MerchantApiController;
use App\Modules\Merchants\Http\MerchantController;
use App\Modules\Merchants\Http\MerchantMandatesController;
use App\Modules\Merchants\Http\PayController;
use Illuminate\Support\Facades\Route;

// Merchants' servers (API key, not a user token).
Route::prefix('merchant-api/payments')->name('v1.merchant-api.')->withoutMiddleware('throttle:api')
    ->middleware(['merchant.key', 'throttle:merchant-api'])->group(function () {
        Route::get('/', [MerchantApiController::class, 'index'])->name('index');
        Route::post('/', [MerchantApiController::class, 'create'])->middleware('idempotent')->name('create');
        Route::get('{payment}', [MerchantApiController::class, 'show'])->name('show');
        Route::post('{payment}/cancel', [MerchantApiController::class, 'cancel'])->name('cancel');
        Route::post('{payment}/refunds', [MerchantApiController::class, 'refund'])->middleware('idempotent')->name('refund');
    });

// Automatic payments: the merchant asks, the customer approves with the PIN.
Route::prefix('merchant-api/mandates')->name('v1.merchant-api.mandates.')->withoutMiddleware('throttle:api')
    ->middleware(['merchant.key', 'throttle:merchant-api'])->group(function () {
        Route::post('/', [MerchantMandatesController::class, 'create'])->middleware('idempotent')->name('create');
        Route::get('{mandate}', [MerchantMandatesController::class, 'show'])->name('show');
        Route::post('{mandate}/cancel', [MerchantMandatesController::class, 'cancel'])->name('cancel');
        Route::post('{mandate}/charges', [MerchantMandatesController::class, 'charge'])->middleware('idempotent')->name('charge');
    });

Route::prefix('pay/mandates')->name('v1.pay.mandates.')->middleware(['auth:sanctum', 'active', 'phone.verified', 'throttle:money'])->group(function () {
    Route::get('/', [MandateController::class, 'index'])->name('index');
    Route::get('{mandate}', [MandateController::class, 'show'])->name('show');
    Route::post('{mandate}/approve', [MandateController::class, 'approve'])->name('approve');
    Route::post('{mandate}/revoke', [MandateController::class, 'revoke'])->name('revoke');
});

// The paying customer (after scanning a QR code or opening a link).
Route::prefix('pay')->name('v1.pay.')->middleware(['auth:sanctum', 'active', 'phone.verified', 'throttle:money'])->group(function () {
    Route::get('intents/{intent}', [PayController::class, 'showIntent'])->name('intent');
    Route::post('intents/{intent}', [PayController::class, 'payIntent'])->middleware('idempotent')->name('intent.pay');
    Route::get('merchants/{code}', [PayController::class, 'showMerchant'])->name('merchant');
    Route::post('merchants/{code}', [PayController::class, 'payMerchant'])->middleware('idempotent')->name('merchant.pay');
});

// The owner, from the app.
Route::prefix('merchants')->name('v1.merchants.')->middleware(['auth:sanctum', 'active', 'phone.verified'])->group(function () {
    Route::post('/', [MerchantController::class, 'apply'])->name('apply');
    Route::get('mine', [MerchantController::class, 'show'])->name('mine');
    Route::get('mine/payments', [MerchantController::class, 'payments'])->name('payments');
    Route::post('mine/payments', [MerchantController::class, 'requestPayment'])->middleware(['idempotent', 'throttle:money'])->name('payments.request');
    Route::get('mine/payments/{payment}', [MerchantController::class, 'payment'])->name('payments.show');
    Route::post('mine/payments/{payment}/cancel', [MerchantController::class, 'cancelPayment'])->name('payments.cancel');
    Route::post('mine/payments/{payment}/refunds', [MerchantController::class, 'refund'])->middleware(['idempotent', 'throttle:money'])->name('refund');
    Route::get('mine/settlement', [MerchantController::class, 'settlement'])->name('settlement');
    Route::post('mine/payouts', [MerchantController::class, 'payout'])->middleware(['idempotent', 'throttle:money'])->name('payout');
    Route::get('mine/api-keys', [MerchantController::class, 'keys'])->name('keys');
    Route::post('mine/api-keys', [MerchantController::class, 'createKey'])->middleware('throttle:pin')->name('keys.create');
    Route::delete('mine/api-keys/{key}', [MerchantController::class, 'revokeKey'])->name('keys.revoke');
});

Route::prefix('admin/merchants')->name('v1.admin.merchants.')->middleware(['auth:sanctum', 'active', 'permission:'.Permissions::MERCHANTS_REVIEW])->group(function () {
    Route::get('/', [AdminMerchantsController::class, 'index'])->name('index');
    Route::post('{merchant}/approve', [AdminMerchantsController::class, 'approve'])->name('approve');
    Route::post('{merchant}/reject', [AdminMerchantsController::class, 'reject'])->name('reject');
    Route::post('{merchant}/suspend', [AdminMerchantsController::class, 'suspend'])->name('suspend');
    Route::post('{merchant}/reinstate', [AdminMerchantsController::class, 'reinstate'])->name('reinstate');
});
