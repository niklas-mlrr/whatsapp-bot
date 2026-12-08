<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * deploy/deploy.sh and the hardening scripts poll /up; the dashboard itself is the SPA served by nginx.
 */
class HealthCheckTest extends TestCase
{
    public function test_health_route_responds(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_backend_root_has_no_page(): void
    {
        $this->get('/')->assertNotFound();
    }
}
