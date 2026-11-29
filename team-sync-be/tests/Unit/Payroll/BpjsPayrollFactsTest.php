<?php

namespace Tests\Unit\Payroll;

use App\DTOs\BpjsPayrollInput;
use App\Exceptions\PayrollStateException;
use App\Models\PayrollBpjsPeriod;
use App\Services\Payroll\BpjsPayrollFacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BpjsPayrollFactsTest extends TestCase
{
    use RefreshDatabase;

    public function test_load_throws_when_period_record_is_missing(): void
    {
        $this->expectException(PayrollStateException::class);
        $this->expectExceptionMessage('Verified BPJS payroll inputs are missing for 2026-04.');

        BpjsPayrollFacts::load('2026-04');
    }

    public function test_load_and_validate_accept_valid_facts_and_reject_invalid_payloads(): void
    {
        $validFacts = [
            'employer_class' => 'ordinary',
            'jkk_class' => 2,
            'jkk_assignment_ref' => 'BPJS-JKK-2026',
            'employees' => [
                10 => [
                    'coverage' => 'private_salaried_ppu_all_five',
                    'basic_wage' => 6_000_000,
                    'fixed_allowances' => 1_000_000,
                    'health_floor' => 4_500_000,
                    'floor_type' => 'umk',
                    'region' => 'DKI Jakarta',
                    'floor_ref' => 'Kepgub 2026',
                ],
            ],
        ];

        PayrollBpjsPeriod::create([
            'contribution_month' => '2026-04',
            'facts' => $validFacts,
        ]);

        $loaded = BpjsPayrollFacts::load('2026-04');
        $this->assertSame($validFacts, $loaded);

        $invalidKeyFacts = $validFacts;
        $invalidKeyFacts['employees'] = [
            0 => $validFacts['employees'][10],
        ];

        try {
            BpjsPayrollFacts::validate('2026-04', $invalidKeyFacts);
            $this->fail('Expected PayrollStateException for non-positive employee key.');
        } catch (PayrollStateException $e) {
            $this->assertSame('BPJS employees must be keyed by staff member ID.', $e->getMessage());
        }

        $invalidClassFacts = $validFacts;
        $invalidClassFacts['jkk_class'] = 9;

        try {
            BpjsPayrollFacts::validate('2026-04', $invalidClassFacts);
            $this->fail('Expected PayrollStateException for out-of-range jkk_class.');
        } catch (PayrollStateException $e) {
            $this->assertStringStartsWith('Invalid BPJS period inputs:', $e->getMessage());
        }
    }

    public function test_for_employee_returns_input_and_rejects_missing_or_exceeding_wage(): void
    {
        $facts = [
            'employer_class' => 'ordinary',
            'jkk_class' => 3,
            'jkk_assignment_ref' => 'REF-3',
            'employees' => [
                7 => [
                    'coverage' => 'private_salaried_ppu_all_five',
                    'basic_wage' => 5_000_000,
                    'fixed_allowances' => 1_000_000,
                    'health_floor' => 4_000_000,
                    'floor_type' => 'ump',
                    'region' => 'Jawa Barat',
                    'floor_ref' => 'SK-2026',
                ],
            ],
        ];

        $input = BpjsPayrollFacts::forEmployee($facts, 7, 6_000_000);
        $this->assertInstanceOf(BpjsPayrollInput::class, $input);
        $this->assertSame(5_000_000, $input->basicWage);
        $this->assertSame(1_000_000, $input->fixedAllowances);
        $this->assertSame(3, $input->jkkRiskClass);
        $this->assertSame(4_000_000, $input->healthFloor);

        try {
            BpjsPayrollFacts::forEmployee($facts, 99, 6_000_000);
            $this->fail('Expected PayrollStateException for missing employee.');
        } catch (PayrollStateException $e) {
            $this->assertSame('Verified BPJS coverage, wage and floor inputs are missing for staff member 99.', $e->getMessage());
        }

        $this->expectException(PayrollStateException::class);
        $this->expectExceptionMessage('BPJS basic wage and fixed allowances exceed recorded monthly pay for staff member 7.');

        BpjsPayrollFacts::forEmployee($facts, 7, 5_999_999);
    }
}
