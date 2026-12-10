<?php

use App\Modules\Transfers\Http\TransferController;
use Illuminate\Support\Facades\Route;

Route::prefix('transfers')->name('v1.transfers.')->middleware(['auth:sanctum', 'active', 'phone.verified', 'throttle:money'])->group(function () {
    Route::post('preview', [TransferController::class, 'preview'])->name('preview');
    Route::post('/', [TransferController::class, 'store'])->middleware('idempotent')->name('store');
});
