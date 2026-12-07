<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        app(RateLimiter::class)->clear('user:1');
        app(RateLimiter::class)->clear('user:2');

        parent::tearDown();
    }

    private function actingUser(): User
    {
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();
        $user->syncRoles(['superadmin']);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_authenticated_requests_expose_rate_limit_headers(): void
    {
        $this->actingUser();

        $response = $this->getJson('/api/v1/my-attendances')->assertOk();

        $response->assertHeader('X-RateLimit-Limit', (string) config('api.authenticated_per_minute'));
        $this->assertNotNull($response->headers->get('X-RateLimit-Remaining'));
    }

    public function test_authenticated_requests_are_throttled_per_user_with_retry_after(): void
    {
        config()->set('api.authenticated_per_minute', 2);

        $this->actingUser();

        $this->getJson('/api/v1/my-attendances')->assertOk();
        $this->getJson('/api/v1/my-attendances')->assertOk();

        $blocked = $this->getJson('/api/v1/my-attendances')->assertStatus(429);

        $blocked->assertHeader('Retry-After');
        $blocked->assertHeader('X-RateLimit-Remaining', '0');
    }

    public function test_another_user_keeps_its_own_budget(): void
    {
        config()->set('api.authenticated_per_minute', 1);

        $this->actingUser();
        $this->getJson('/api/v1/my-attendances')->assertOk();
        $this->getJson('/api/v1/my-attendances')->assertStatus(429);

        // A different user must not inherit the first user's exhausted budget.
        $second = User::factory()->create();
        $second->syncRoles(['superadmin']);
        Sanctum::actingAs($second);
        app(RateLimiter::class)->clear('user:'.$second->id);
        $this->getJson('/api/v1/my-attendances')->assertOk();
    }

    public function test_login_is_keyed_by_email_so_one_address_cannot_lock_others_out(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $target = User::factory()->create(['password' => bcrypt('secret-pass')]);
        $other = User::factory()->create(['password' => bcrypt('secret-pass')]);

        app(RateLimiter::class)->clear($target->email.'|127.0.0.1');
        app(RateLimiter::class)->clear($other->email.'|127.0.0.1');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/login', [
                'email' => $target->email,
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/login', [
            'email' => $target->email,
            'password' => 'wrong-password',
        ])->assertStatus(429);

        // Same IP, different account: still allowed.
        $this->postJson('/api/v1/login', [
            'email' => $other->email,
            'password' => 'secret-pass',
        ])->assertOk();
    }
}
