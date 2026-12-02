<?php

namespace Tests\Feature\Api\V1\App;

use App\Modules\Employees\Infrastructure\Models\Employee;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class SalaryStatementPdfTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function period(): PayrollPeriod
    {
        return PayrollPeriod::create([
            'period' => '2026-10',
            'starts_on' => '2026-10-01',
            'ends_on' => '2026-10-31',
            'pay_date' => '2026-10-25',
            'status' => PayrollPeriod::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);
    }

    private function statement(Employee $employee, array $overrides = []): SalaryStatement
    {
        $compensation = $this->makeCompensation($employee);

        $statement = SalaryStatement::create(array_merge([
            'payroll_period_id' => $this->period()->id,
            'employee_id' => $employee->id,
            'employee_compensation_id' => $compensation->id,
            'version' => 1,
            'currency' => 'IDR',
            'total_earnings' => 5000000,
            'total_deductions' => 50000,
            'net_salary' => 4950000,
            'status' => SalaryStatement::STATUS_PUBLISHED,
            'flags' => [],
            'published_at' => now(),
        ], $overrides));

        $statement->components()->createMany([
            [
                'kind' => 'earning',
                'code' => 'base_salary',
                'label' => 'Gaji Pokok',
                'amount' => 5000000,
                'source' => 'compensation',
                'sort_order' => 0,
            ],
            [
                'kind' => 'deduction',
                'code' => 'late_penalty',
                'label' => 'Potongan Keterlambatan',
                'explanation' => '2 hari × Rp 25.000',
                'quantity' => 2,
                'rate' => 25000,
                'amount' => 50000,
                'source' => 'attendance',
                'sort_order' => 1,
            ],
        ]);

        return $statement;
    }

    private function employeeUser(array $attributes = []): array
    {
        $user = $this->makeEmployeeUser();
        $employee = $this->makeEmployeeRecord(array_merge([
            'user_id' => $user->id,
            'full_name' => 'Rina Pratiwi',
        ], $attributes));

        Sanctum::actingAs($user);

        return [$user, $employee];
    }

    private function signedRequestPath(string $url): string
    {
        return parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }

    public function test_employee_gets_a_short_lived_signed_pdf_url_for_own_statement(): void
    {
        [, $employee] = $this->employeeUser();
        $statement = $this->statement($employee);

        $response = $this->getJson("/api/v1/salary-statements/{$statement->id}/pdf")
            ->assertOk()
            ->assertJsonStructure(['data' => ['url', 'expires_at']]);

        $url = (string) $response->json('data.url');

        $this->assertStringContainsString('/api/v1/salary-statements/'.$statement->id.'/pdf/download', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('expires=', $url);
    }

    public function test_signed_url_returns_a_pdf_document(): void
    {
        [, $employee] = $this->employeeUser();
        $statement = $this->statement($employee);

        $url = (string) $this->getJson("/api/v1/salary-statements/{$statement->id}/pdf")
            ->assertOk()
            ->json('data.url');

        $response = $this->get($this->signedRequestPath($url));

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    public function test_employee_cannot_get_a_pdf_url_for_another_employees_statement(): void
    {
        $this->employeeUser();
        $other = $this->makeEmployeeRecord();
        $statement = $this->statement($other);

        $this->getJson("/api/v1/salary-statements/{$statement->id}/pdf")->assertNotFound();
    }

    public function test_tampered_signed_url_is_rejected(): void
    {
        [, $employee] = $this->employeeUser();
        $statement = $this->statement($employee);

        $url = (string) $this->getJson("/api/v1/salary-statements/{$statement->id}/pdf")
            ->assertOk()
            ->json('data.url');

        $tampered = preg_replace('/signature=[^&]+/', 'signature=invalid', $url);

        $this->get($this->signedRequestPath((string) $tampered))->assertForbidden();
    }
}
