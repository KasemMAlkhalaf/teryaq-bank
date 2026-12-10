<?php

use App\Modules\Bills\Http\BillController;
use App\Modules\Identity\Permissions;
use Illuminate\Support\Facades\Route;

Route::prefix('bills')->name('v1.bills.')->middleware(['auth:sanctum', 'active', 'phone.verified', 'throttle:money'])->group(function () {
    Route::get('billers', [BillController::class, 'billers'])->name('billers');
    Route::post('inquiry', [BillController::class, 'inquire'])->name('inquiry');
    Route::post('pay', [BillController::class, 'pay'])->middleware('idempotent')->name('pay');
    Route::get('payments', [BillController::class, 'index'])->name('payments');
});

Route::get('admin/bill-payments', [BillController::class, 'admin'])
    ->middleware(['auth:sanctum', 'active', 'permission:'.Permissions::LEDGER_VIEW])
    ->name('v1.admin.bill-payments');
