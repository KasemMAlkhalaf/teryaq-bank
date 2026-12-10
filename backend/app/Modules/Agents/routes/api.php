<?php

use App\Modules\Agents\Http\AdminAgentsController;
use App\Modules\Agents\Http\AgentController;
use App\Modules\Agents\Http\WithdrawalController;
use App\Modules\Identity\Permissions;
use Illuminate\Support\Facades\Route;

// The customer's cash withdrawals.
Route::prefix('withdrawals')->name('v1.withdrawals.')->middleware(['auth:sanctum', 'active', 'phone.verified', 'throttle:money'])->group(function () {
    Route::get('/', [WithdrawalController::class, 'index'])->name('index');
    Route::post('quote', [WithdrawalController::class, 'quote'])->name('quote');
    Route::post('/', [WithdrawalController::class, 'store'])->middleware('idempotent')->name('store');
    Route::post('{withdrawal}/cancel', [WithdrawalController::class, 'cancel'])->name('cancel');
});

// The agent's point of sale.
Route::prefix('agent')->name('v1.agent.')->middleware(['auth:sanctum', 'active', 'permission:'.Permissions::AGENT_PORTAL, 'throttle:money'])->group(function () {
    Route::get('/', [AgentController::class, 'show'])->name('show');
    Route::get('transactions', [AgentController::class, 'transactions'])->name('transactions');
    Route::post('cash-in', [AgentController::class, 'cashIn'])->middleware('idempotent')->name('cash-in');
    Route::post('cash-out', [AgentController::class, 'cashOut'])->middleware('idempotent')->name('cash-out');
});

Route::prefix('admin/agents')->name('v1.admin.agents.')->middleware(['auth:sanctum', 'active', 'permission:'.Permissions::AGENTS_MANAGE])->group(function () {
    Route::get('/', [AdminAgentsController::class, 'index'])->name('index');
    Route::post('/', [AdminAgentsController::class, 'store'])->name('store');
});
