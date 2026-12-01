<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Guest access: protected operational routes redirect; intentional public routes remain open.
 */
class PersonAuthenticationR13RouteAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_guest_is_redirected_from_protected_operational_routes(): void
    {
        foreach (['/exams', '/enrollments', '/promotions', '/options/school-sections', '/settings/general'] as $uri) {
            $this->get($uri)->assertRedirect(route('login'));
        }
    }

    public function test_intentional_public_routes_remain_accessible(): void
    {
        $this->get('/')->assertOk();
        $this->get(route('login'))->assertOk();
        // Public application entry (Phase 2) remains guest-accessible when registered.
        if (Route::has('public.apply.show')) {
            $this->get(route('public.apply.show'))->assertOk();
        }
    }
}
