<?php

namespace Tests\Feature\Security;

use App\Models\OptimalPath;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\TimesheetFixtures;
use Tests\TestCase;

/** hotfix/lockdown: no public sign-up, admin-only planning and live positions, no account deletion, driver-only API. */
class LockdownTest extends TestCase
{
    use RefreshDatabase, TimesheetFixtures;

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function route(User $creator, ?User $driver = null): OptimalPath
    {
        return OptimalPath::create([
            'user_id' => $creator->id, 'employee_id' => $driver?->id, 'optimal_path' => 'A -> B', 'total_weight' => '1',
            'optimize_type' => 'distance', 'status' => 'planned', 'locations' => ['A', 'B'],
        ]);
    }

    // ---- a. Registration ----------------------------------------------------

    public function test_public_registration_is_gone(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'Stranger', 'email' => 'stranger@example.com', 'password' => 'password', 'password_confirmation' => 'password',
        ])->assertNotFound();

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'stranger@example.com']);
    }

    public function test_login_page_has_no_sign_up_link(): void
    {
        $this->get('/login')->assertOk()->assertDontSee('/register')->assertSee('Ask your administrator');
    }

    // ---- b. Route planning and maps: admin only -----------------------------

    public function test_route_planning_and_map_endpoints_are_admin_only(): void
    {
        $admin = $this->user('admin');
        $route = $this->route($admin);

        $calls = [
            ['get', '/optimal-path'],
            ['post', '/deriveTSP'],
            ['post', '/save-route'],
            ['get', '/user-routes'],
            ['get', "/route/{$route->id}"],
            ['delete', "/route/{$route->id}"],
            ['get', "/routes/{$route->id}/map"],
        ];

        foreach (['driver', 'employee'] as $role) {
            $this->actingAs($this->user($role));
            foreach ($calls as [$method, $url]) {
                $this->{$method.'Json'}($url)->assertForbidden();
            }
        }

        auth()->logout();
        foreach ($calls as [$method, $url]) {
            $this->{$method.'Json'}($url)->assertUnauthorized();
        }

        $this->assertModelExists($route);

        $this->actingAs($admin);
        $this->get('/optimal-path')->assertOk();
        $this->getJson("/route/{$route->id}")->assertOk();
        $this->postJson('/deriveTSP', [])->assertStatus(422); // reached the controller (validation), no Google call
    }

    public function test_api_derive_tsp_needs_an_admin(): void
    {
        $this->postJson('/api/deriveTSP', [])->assertUnauthorized();

        Sanctum::actingAs($this->user('driver'));
        $this->postJson('/api/deriveTSP', [])->assertForbidden();

        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/deriveTSP', [])->assertStatus(422);
    }

    public function test_drivers_dashboard_has_no_route_planner(): void
    {
        $this->actingAs($this->user('driver'));

        $html = $this->get('/dashboard')->assertOk()
            ->assertDontSee('Your Saved Routes')
            ->assertDontSee('Locate Optimal Path')
            ->getContent();

        // the page-load handler must not fetch the (admin-only) saved routes
        $this->assertDoesNotMatchRegularExpression("/DOMContentLoaded', function\\(\\) \\{\\s*loadRoutes\\(\\);/", $html);
        $this->assertMatchesRegularExpression("/DOMContentLoaded', function\\(\\) \\{\\s*loadTodayReminders\\(\\);/", $html);
    }

    public function test_admins_dashboard_keeps_the_route_planner(): void
    {
        $this->actingAs($this->user('admin'));

        $this->get('/dashboard')->assertOk()->assertSee('Your Saved Routes')->assertSee('Locate Optimal Path');
    }

    // ---- c. Live driver positions: admin only -------------------------------

    public function test_live_driver_positions_are_admin_only(): void
    {
        $driver = $this->user('driver');
        DB::table('driver_locations')->insert(['driver_id' => $driver->id, 'lat' => -27.47, 'lng' => 153.02, 'created_at' => now(), 'updated_at' => now()]);

        $this->getJson('/live-driver-locations')->assertUnauthorized();

        $this->actingAs($this->user('employee'));
        $this->getJson('/live-driver-locations')->assertForbidden();

        $this->actingAs($driver);
        $this->getJson('/live-driver-locations')->assertForbidden();

        $this->actingAs($this->user('admin'));
        $this->getJson('/live-driver-locations')->assertOk()->assertJsonPath('0.driver_name', $driver->name);
    }

    // ---- d. No self-service deletion; delete = deactivate --------------------

    public function test_users_cannot_delete_their_own_account(): void
    {
        $driver = $this->user('driver');
        $this->actingAs($driver);

        $this->get('/profile')->assertOk()->assertDontSee('Delete Account');
        $this->delete('/profile', ['password' => 'password'])->assertStatus(405);

        $this->assertNotSoftDeleted($driver);
    }

    public function test_deleting_a_user_deactivates_them_and_keeps_their_routes(): void
    {
        $admin = $this->user('admin');
        $driver = $this->user('driver');
        $created = $this->route($driver);
        $assigned = $this->route($admin, $driver);
        $driver->createToken('driver-mobile-app');

        $driver->deactivate();

        $this->assertSoftDeleted($driver);
        $this->assertModelExists($created);
        $this->assertModelExists($assigned);
        $this->assertSame($driver->id, $assigned->fresh()->employee_id);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $driver->id]);

        // can't log in again, on the web or in the app
        $this->post('/login', ['email' => $driver->email, 'password' => 'password']);
        $this->assertGuest();
        $this->postJson('/api/login', ['email' => $driver->email, 'password' => 'password'])->assertUnauthorized();

        // deleting the admin who planned the route keeps it too
        $admin->delete();
        $this->assertModelExists($assigned);
    }

    public function test_a_user_can_never_be_hard_deleted(): void
    {
        $driver = $this->user('driver');

        $this->expectException(\LogicException::class);
        $driver->forceDelete();
    }

    public function test_the_database_refuses_to_delete_a_user_who_has_routes(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite keeps the old cascade FK (Laravel 10 cannot alter FKs there); checked on MySQL/MariaDB.');
        }

        $driver = $this->user('driver');
        $route = $this->route($this->user('admin'), $driver);

        try {
            DB::table('users')->where('id', $driver->id)->delete();
            $this->fail('A raw DELETE of a user with routes succeeded');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('foreign key constraint', strtolower($e->getMessage()));
        }

        $this->assertModelExists($route);
    }

    // ---- e. Driver-only API -------------------------------------------------

    public function test_api_login_issues_tokens_to_drivers_only(): void
    {
        foreach (['driver', 'employee'] as $role) {
            $user = $this->user($role);
            $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
                ->assertOk()->assertJsonStructure(['token', 'user']);
        }

        $admin = $this->user('admin');
        $this->postJson('/api/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertForbidden()->assertJsonPath('code', 'drivers_only')->assertJsonMissingPath('token');
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $admin->id]);

        $this->postJson('/api/login', ['email' => $admin->email, 'password' => 'wrong'])->assertUnauthorized();
        $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'password'])->assertUnauthorized();
    }

    public function test_every_driver_api_endpoint_refuses_non_drivers(): void
    {
        $admin = $this->user('admin');
        $route = $this->route($admin, $admin); // even "assigned" to the admin
        $timesheet = $this->makeTimesheet($this->makePartner(), $admin, 60); // real ids, so the role check (not a 404) answers

        $calls = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/driver/'))
            ->map(fn ($r) => [collect($r->methods())->reject(fn ($m) => $m === 'HEAD')->first(), '/'.$r->uri()]);

        $this->assertGreaterThanOrEqual(10, $calls->count());

        Sanctum::actingAs($admin);
        foreach ($calls as [$method, $uri]) {
            $url = str_replace(['{route}', '{timesheet}', '{index}', '{stop}'], [$route->id, $timesheet->id, 0, 'x'], $uri);
            $this->json($method, $url)->assertForbidden()->assertJsonPath('code', 'drivers_only');
        }
    }

    public function test_drivers_still_use_the_api(): void
    {
        $driver = $this->user('driver');
        $this->route($this->user('admin'), $driver);
        Sanctum::actingAs($driver);

        $this->getJson('/api/driver/today-route')->assertOk();
        $this->getJson('/api/driver/me')->assertOk();
    }

    // ---- f. Settings page removed; nothing 500s ------------------------------

    public function test_settings_page_is_gone_and_every_menu_page_renders(): void
    {
        foreach (['driver', 'admin'] as $role) {
            $this->actingAs($this->user($role));

            $this->get('/settings')->assertNotFound();

            foreach (['/dashboard', '/profile', '/driver-logbook'] as $url) {
                $this->get($url)->assertOk()->assertSee(route('profile.edit'), false)->assertDontSee('/settings', false);
            }
        }

        foreach (['/admin', '/admin/employees', '/admin/employee-logs', '/admin/assign-saved-route', '/optimal-path', '/timesheets'] as $url) {
            $this->get($url)->assertOk();
        }
    }
}
