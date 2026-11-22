<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    public function test_api_health_endpoint_returns_a_json_status(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'status' => 'ok',
                    'service' => 'Laravel CRM API',
                ],
            ]);
    }

    public function test_readiness_endpoint_reports_database_availability(): void
    {
        $this->getJson('/api/v1/health/ready')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'status' => 'ok',
                    'service' => 'Laravel CRM API',
                    'checks' => [
                        'database' => 'ok',
                    ],
                ],
            ]);
    }

    public function test_readiness_endpoint_returns_service_unavailable_without_exposing_database_errors(): void
    {
        $defaultConnection = DB::getDefaultConnection();
        $mysqlConfig = config('database.connections.mysql');

        config([
            'database.connections.unavailable' => array_merge($mysqlConfig, [
                'host' => '127.0.0.1',
                'port' => 1,
                'options' => [],
            ]),
        ]);
        DB::setDefaultConnection('unavailable');

        try {
            $this->getJson('/api/v1/health/ready')
                ->assertStatus(503)
                ->assertExactJson([
                    'data' => [
                        'status' => 'unavailable',
                        'service' => 'Laravel CRM API',
                        'checks' => [
                            'database' => 'failed',
                        ],
                    ],
                ])
                ->assertDontSee('SQLSTATE')
                ->assertDontSee('127.0.0.1');

            $this->assertArrayNotHasKey('unavailable', DB::getConnections());
        } finally {
            DB::setDefaultConnection($defaultConnection);
            DB::purge('unavailable');
        }
    }

    public function test_framework_health_endpoint_returns_successful_response(): void
    {
        $this->get('/up')->assertOk();
    }
}
