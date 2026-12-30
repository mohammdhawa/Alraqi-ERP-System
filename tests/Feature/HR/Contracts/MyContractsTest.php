<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Contracts;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\RenewalAdvice;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The employee reads their own contracts (contracts design §8, §10.3). */
class MyContractsTest extends TestCase
{
    use ContractFixtures;
    use RefreshDatabase;

    private const URL = '/api/me/contracts';

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->employee = $this->contracted();
        Sanctum::actingAs($this->accountOf($this->employee));
    }

    public function test_the_employee_reads_their_own(): void
    {
        $paper = $this->paper($this->employee, EmployeeDocumentType::Contract, ['original_name' => 'عقد.pdf']);
        $secret = ['hr_note' => 'سر', 'advice' => RenewalAdvice::DoNotRenew, 'advice_note' => 'سر', 'advised_at' => now()];
        $this->contractOf($this->employee, $this->day(-200), $this->day(-50), $secret);
        $this->contractOf($this->employee, $this->day(-50), $this->day(40), ['employee_document_id' => $paper->id, ...$secret]);
        $this->contractOf($this->employee, $this->day(40), $this->day(130));
        $this->contractOf($this->contracted(), $this->day(-50), $this->day(40));

        $response = $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.state.value', 'active')
            ->assertJsonCount(3, 'data.contracts')
            ->assertJsonPath('data.contracts.1.kind.label', 'قصير')
            ->assertJsonPath('data.contracts.1.ends_on', $this->day(40))
            ->assertJsonPath('data.contracts.1.counts_until', $this->day(39))
            ->assertJsonPath('data.contracts.1.copy', ['id' => $paper->id, 'original_name' => 'عقد.pdf', 'mime_type' => 'application/pdf'])
            ->assertJsonPath('data.contracts.2.copy', null);

        $contracts = $response->json('data.contracts');
        $this->assertSame(['upcoming', 'current', 'past'], array_column($contracts, 'standing'));
        foreach ($contracts as $contract) {
            $this->assertSame(['id', 'kind', 'starts_on', 'ends_on', 'counts_until', 'standing', 'copy'], array_keys($contract));
        }
        $this->get("/api/me/papers/{$paper->id}/file")->assertOk();
    }

    public function test_no_contract_yet(): void
    {
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.contracts', [])->assertJsonPath('data.state.value', 'missing');
    }

    public function test_an_account_without_an_employee(): void
    {
        Sanctum::actingAs(User::factory()->create(['employee_id' => null, 'must_change_password' => false]));
        $expected = $this->getJson('/api/me/papers');

        foreach ([$this->getJson(self::URL), $this->getJson('/api/me/contract-renewals'), $this->putJson('/api/me/contract-renewals/1', ['advice' => 1])] as $answer) {
            $this->assertSame([$expected->status(), $expected->json('message')], [$answer->status(), $answer->json('message')]);
        }
    }
}
