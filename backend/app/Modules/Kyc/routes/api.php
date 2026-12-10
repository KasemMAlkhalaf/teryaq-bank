<?php

use App\Modules\Identity\Permissions;
use App\Modules\Kyc\Http\AdminKycController;
use App\Modules\Kyc\Http\KycController;
use Illuminate\Support\Facades\Route;

Route::prefix('kyc')->name('v1.kyc.')->middleware(['auth:sanctum', 'active', 'phone.verified'])->group(function () {
    Route::get('/', [KycController::class, 'show'])->name('show');
    Route::post('/', [KycController::class, 'store'])->middleware('throttle:pin')->name('store');
});

Route::prefix('admin/kyc')->name('v1.admin.kyc.')->middleware(['auth:sanctum', 'active', 'permission:'.Permissions::KYC_REVIEW])->group(function () {
    Route::get('/', [AdminKycController::class, 'index'])->name('index');
    Route::get('{submission}', [AdminKycController::class, 'show'])->name('show');
    Route::get('{submission}/documents/{document}', [AdminKycController::class, 'document'])->name('document');
    Route::post('{submission}/approve', [AdminKycController::class, 'approve'])->name('approve');
    Route::post('{submission}/reject', [AdminKycController::class, 'reject'])->name('reject');
});
