<?php

namespace App\Shared\Http\Controllers;

use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * GET /api/v1/health — is the backend and everything it depends on up?
 * 200 when every check passes, 503 otherwise. Reports only up/down and
 * timings: no hostnames, versions or error text, since it's public.
 */
class HealthController
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => fn () => DB::select('select 1'),
            'redis' => fn () => Redis::connection()->ping(),
        ];

        $results = [];
        foreach ($checks as $name => $check) {
            $start = hrtime(true);
            try {
                $check();
                $ok = true;
            } catch (Throwable $e) {
                report($e);
                $ok = false;
            }
            $results[$name] = [
                'status' => $ok ? 'up' : 'down',
                'ms' => round((hrtime(true) - $start) / 1e6, 1),
            ];
        }

        $healthy = collect($results)->every(fn ($r) => $r['status'] === 'up');

        return response()->json(['data' => [
            'status' => $healthy ? 'ok' : 'degraded',
            'service' => 'teryaq-bank-api',
            'version' => 'v1',
            'time' => now()->toIso8601String(),
            'checks' => $results,
        ]], $healthy ? 200 : 503, [], ApiResponse::JSON_FLAGS);
    }
}
