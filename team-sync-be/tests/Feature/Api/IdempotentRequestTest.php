<?php

namespace Tests\Feature\Api;

use App\Models\Meeting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IdempotentRequestTest extends TestCase
{
    use RefreshDatabase;

    private function actingUser(): User
    {
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();
        $user->syncRoles(['superadmin']);
        Sanctum::actingAs($user);

        return $user;
    }

    private function payload(): array
    {
        return [
            'title' => 'Idempotency Probe Meeting',
            'scheduled_at' => now()->addDays(2)->toDateTimeString(),
        ];
    }

    public function test_replaying_the_same_key_returns_the_first_response_without_a_second_row(): void
    {
        $this->actingUser();

        $first = $this->withHeader('Idempotency-Key', 'probe-key-1')
            ->postJson('/api/v1/meetings', $this->payload())
            ->assertCreated();

        $replay = $this->withHeader('Idempotency-Key', 'probe-key-1')
            ->postJson('/api/v1/meetings', $this->payload())
            ->assertCreated();

        $replay->assertHeader('Idempotent-Replayed', 'true');
        expect($replay->json('data.id'))->toBe($first->json('data.id'))
            ->and(Meeting::where('title', 'Idempotency Probe Meeting')->count())->toBe(1);
    }

    public function test_a_different_body_with_the_same_key_is_rejected(): void
    {
        $this->actingUser();

        $this->withHeader('Idempotency-Key', 'probe-key-2')
            ->postJson('/api/v1/meetings', $this->payload())
            ->assertCreated();

        $this->withHeader('Idempotency-Key', 'probe-key-2')
            ->postJson('/api/v1/meetings', ['title' => 'Different Meeting', 'scheduled_at' => now()->addDays(3)->toDateTimeString()])
            ->assertStatus(409);

        expect(Meeting::count())->toBe(1);
    }

    public function test_a_request_without_the_header_still_creates_rows_as_before(): void
    {
        $this->actingUser();

        $this->postJson('/api/v1/meetings', $this->payload())->assertCreated();
        $this->postJson('/api/v1/meetings', $this->payload())->assertCreated();

        expect(Meeting::where('title', 'Idempotency Probe Meeting')->count())->toBe(2);
    }

    public function test_keys_are_scoped_per_user(): void
    {
        $this->actingUser();

        $this->withHeader('Idempotency-Key', 'shared-key')
            ->postJson('/api/v1/meetings', $this->payload())
            ->assertCreated();

        $second = User::factory()->create();
        $second->syncRoles(['superadmin']);
        Sanctum::actingAs($second);

        $this->withHeader('Idempotency-Key', 'shared-key')
            ->postJson('/api/v1/meetings', $this->payload())
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');

        expect(Meeting::where('title', 'Idempotency Probe Meeting')->count())->toBe(2);
    }
}
