<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'data' => [
                'status' => 'ok',
                'service' => config('app.name'),
            ],
        ]);
    }

    public function readiness(): JsonResponse
    {
        try {
            DB::selectOne('select 1');
        } catch (Throwable $exception) {
            report($exception);

            // Discard a failed or stale PDO so the next readiness probe can reconnect.
            DB::purge();

            return response()->json([
                'data' => [
                    'status' => 'unavailable',
                    'service' => config('app.name'),
                    'checks' => [
                        'database' => 'failed',
                    ],
                ],
            ], 503);
        }

        return response()->json([
            'data' => [
                'status' => 'ok',
                'service' => config('app.name'),
                'checks' => [
                    'database' => 'ok',
                ],
            ],
        ]);
    }
}
