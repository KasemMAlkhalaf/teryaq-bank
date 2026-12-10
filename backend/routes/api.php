<?php

use App\Shared\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

// Mounted at /api/v1 (bootstrap/app.php). Business endpoints live in each
// module's routes/api.php.

Route::get('health', HealthController::class)->withoutMiddleware('throttle:api');
