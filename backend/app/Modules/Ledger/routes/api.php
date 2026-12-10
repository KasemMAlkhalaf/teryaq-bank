<?php

use App\Modules\Identity\Permissions;
use App\Modules\Ledger\Http\Controllers\AdminLedgerController;
use App\Modules\Ledger\Http\Controllers\AdminOverviewController;
use App\Modules\Ledger\Http\Controllers\LedgerRequestsController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/ledger')->name('v1.admin.ledger.')->middleware(['auth:sanctum', 'active'])->group(function () {
    Route::middleware('permission:'.Permissions::LEDGER_VIEW)->group(function () {
        Route::get('accounts', [AdminLedgerController::class, 'accounts'])->name('accounts');
        Route::get('accounts/{account}', [AdminLedgerController::class, 'account'])->name('accounts.show');
        Route::get('accounts/{account}/lines', [AdminLedgerController::class, 'lines'])->name('accounts.lines');
        Route::get('entries/{reference}', [AdminLedgerController::class, 'entry'])->name('entries.show');
        Route::get('verify', [AdminLedgerController::class, 'verify'])->name('verify');
        Route::get('requests', [LedgerRequestsController::class, 'index'])->name('requests.index');
    });

    // Two-person rule: one asks, another approves (ADR-7).
    Route::post('requests', [LedgerRequestsController::class, 'store'])
        ->middleware('permission:'.Permissions::LEDGER_ADJUST)->name('requests.store');
    Route::middleware('permission:'.Permissions::LEDGER_APPROVE)->group(function () {
        Route::post('requests/{ledgerRequest}/approve', [LedgerRequestsController::class, 'approve'])->name('requests.approve');
        Route::post('requests/{ledgerRequest}/reject', [LedgerRequestsController::class, 'reject'])->name('requests.reject');
    });

    Route::middleware('permission:'.Permissions::ACCOUNTS_FREEZE)->group(function () {
        Route::post('accounts/{account}/freeze', [AdminLedgerController::class, 'freeze'])->name('accounts.freeze');
        Route::post('accounts/{account}/unfreeze', [AdminLedgerController::class, 'unfreeze'])->name('accounts.unfreeze');
    });
});

// The staff dashboard's home (every staff role has users.view).
Route::get('admin/overview', AdminOverviewController::class)
    ->middleware(['auth:sanctum', 'active', 'permission:'.Permissions::USERS_VIEW])
    ->name('v1.admin.overview');
