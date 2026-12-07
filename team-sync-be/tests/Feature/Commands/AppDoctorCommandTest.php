<?php

namespace Tests\Feature\Commands;

use App\Models\Company;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppDoctorCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_doctor_fails_when_company_is_missing(): void
    {
        $this->seed(RoleSeeder::class);

        $this->artisan('app:doctor')
            ->expectsOutputToContain('[FAIL] Company seeded: No company record found.')
            ->expectsOutputToContain('Application doctor found 1 blocking issue(s).')
            ->assertExitCode(1);
    }

    public function test_app_doctor_passes_with_company(): void
    {
        $this->seed(RoleSeeder::class);

        Company::query()->create([
            'name' => 'Indorep Internet Cafe & Gaming Spaces',
            'slug' => 'indorep',
            'domain' => 'indorep.local',
            'timezone' => 'Asia/Jakarta',
            'locale' => 'id',
            'currency' => 'IDR',
            'is_active' => true,
            'settings' => [],
        ]);

        $this->artisan('app:doctor')
            ->expectsOutputToContain('[PASS] Database connection')
            ->expectsOutputToContain('[PASS] Company seeded')
            ->expectsOutputToContain('Application doctor completed without blocking issues.')
            ->assertExitCode(0);
    }
}
