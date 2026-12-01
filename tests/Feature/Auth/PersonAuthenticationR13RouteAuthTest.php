<?php

namespace Tests\Feature\Auth;

use App\Models\School;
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
        $uris = [
            '/exams',
            '/enrollments',
            '/promotions',
            '/options/school-sections',
        ];
        if (Route::has('settings.general.security')) {
            $uris[] = route('settings.general.security', absolute: false);
        }

        foreach ($uris as $uri) {
            $this->get($uri)->assertRedirect(route('login'));
        }
    }

    public function test_intentional_public_routes_remain_accessible(): void
    {
        $this->get('/')->assertOk();
        $this->get(route('login'))->assertOk();
    }

    public function test_public_application_requires_school_context(): void
    {
        if (! Route::has('public.apply.show')) {
            $this->markTestSkipped('public.apply.show not registered');
        }

        // Without active school — fail closed (tenant isolation).
        if (app()->bound('schoolManager')) {
            try {
                app('schoolManager')->setActiveSchool(null);
            } catch (\Throwable) {
                // some managers may not accept null
            }
        }
        $this->get(route('public.apply.show'))->assertNotFound();

        // With valid school context — guest may access the apply page.
        $school = School::factory()->create();
        if (app()->bound('schoolManager')) {
            app('schoolManager')->setActiveSchool($school);
        }
        $this->get(route('public.apply.show'))->assertOk();
    }
}
