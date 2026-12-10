<?php

use App\Modules\Wallets\Http\Controllers\WalletController;
use Illuminate\Support\Facades\Route;

Route::prefix('wallet')->name('v1.wallet.')->middleware(['auth:sanctum', 'active', 'phone.verified'])->group(function () {
    Route::get('/', [WalletController::class, 'show'])->name('show');
    Route::get('transactions', [WalletController::class, 'transactions'])->name('transactions');
});
