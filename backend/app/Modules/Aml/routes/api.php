<?php

use App\Modules\Aml\Http\AdminAmlController;
use App\Modules\Identity\Permissions;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/aml/alerts')->name('v1.admin.aml.')->middleware(['auth:sanctum', 'active', 'permission:'.Permissions::AML_REVIEW])->group(function () {
    Route::get('/', [AdminAmlController::class, 'index'])->name('index');
    Route::post('{alert}/resolve', [AdminAmlController::class, 'resolve'])->name('resolve');
});
