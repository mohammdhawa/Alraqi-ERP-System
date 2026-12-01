<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Enums\DocumentStatus;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Services\DocumentStatistics;
use App\Modules\HR\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Pdfs;
use Tests\TestCase;

/**
 * GET /api/documents/statistics — the administrator's figures (round I.8): by
 * status, by month, the latest.
 */
class DocumentStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private Employee $approver;

    protected function setUp(): void
    {
        parent::setUp();

        // The documents are made at the same "now" the summary is asked for:
        // otherwise a run on another month (first seen 2026-12-01) creates
        // them outside the twelve months the test reads.
        $this->travelTo($this->now());

        Storage::fake('local');

        $root = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        $division = Department::create(['name' => 'إدارة المالية', 'level' => 2, 'parent_id' => $root->id, 'sector' => 1]);
        $section = Department::create(['name' => 'قسم الحسابات', 'level' => 3, 'parent_id' => $division->id]);

        $accountFor = static function (Department $unit): Employee {
            $employee = Employee::factory()->create();
            $unit->update(['manager_id' => $employee->id]);
            User::factory()->create(['employee_id' => $employee->id, 'must_change_password' => false]);

            return $employee;
        };

        $accountFor($root);
        $creator = $accountFor($division);
        $this->approver = $accountFor($section);
        $this->creator = User::query()->where('employee_id', $creator->id)->firstOrFail();
    }

    private function send(string $title): Document
    {
        Sanctum::actingAs($this->creator);

        $this->post('/api/documents', [
            'title'     => $title,
            'file'      => UploadedFile::fake()->createWithContent('letter.pdf', Pdfs::plain()),
            'approvers' => [$this->approver->id],
        ], ['Accept' => 'application/json'])->assertCreated();

        return Document::query()->latest('id')->firstOrFail();
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-30 12:00:00', 'Asia/Damascus');
    }

    public function test_counts_by_status_with_zeros(): void
    {
        $this->send('أول');
        $closed = $this->send('ثان');
        Document::query()->whereKey($closed->id)->update(['status' => DocumentStatus::NotCompleted->value]);

        $summary = app(DocumentStatistics::class)->summary($this->now());

        $this->assertSame(2, $summary['total']);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], array_column($summary['by_status'], 'value'));
        $counts = array_column($summary['by_status'], 'count', 'value');
        $this->assertSame(1, $counts[1]);
        $this->assertSame(1, $counts[7]);
        $this->assertSame(0, $counts[2]);
        $this->assertSame('قيد الاعتماد', $summary['by_status'][0]['label']);
    }

    public function test_a_deleted_document_counts_nowhere(): void
    {
        $this->send('يبقى');
        $this->send('يُحذف')->delete();

        $summary = app(DocumentStatistics::class)->summary($this->now());

        $this->assertSame(1, $summary['total']);
        $this->assertSame(1, array_sum(array_column($summary['by_month'], 'created')));
        $this->assertCount(1, $summary['latest']);
    }

    public function test_twelve_months_oldest_first_in_damascus_time(): void
    {
        $late = $this->send('آخر أكتوبر بتوقيت غرينتش');
        Document::query()->whereKey($late->id)->update([
            'created_at' => Carbon::parse('2026-10-31T22:00:00Z')->setTimezone('Asia/Damascus'),
        ]);
        $old = $this->send('قبل سنة');
        Document::query()->whereKey($old->id)->update(['created_at' => Carbon::parse('2025-11-15 10:00:00', 'Asia/Damascus')]);

        $months = app(DocumentStatistics::class)->summary($this->now())['by_month'];

        $this->assertCount(12, $months);
        $this->assertSame('2025-12', $months[0]['month']);
        $this->assertSame('2026-11', $months[11]['month']);
        $this->assertSame(1, $months[11]['created']);
        $this->assertSame(0, $months[10]['created']);
        $this->assertSame(1, array_sum(array_column($months, 'created')));
    }

    public function test_latest_is_the_ten_newest(): void
    {
        $ids = [];
        foreach (range(1, 11) as $n) {
            $ids[] = $this->send("مستند {$n}")->id;
        }

        $this->actingAsUserWithPermissions(['documents.view']);
        $latest = $this->getJson('/api/documents/statistics')->assertOk()->json('data.latest');

        $this->assertSame(array_reverse(array_slice($ids, 1)), array_column($latest, 'id'));
        $this->assertArrayHasKey('approval_id', $latest[0]);
    }

    public function test_without_documents_view_is_refused(): void
    {
        Sanctum::actingAs($this->creator);

        $this->getJson('/api/documents/statistics')
            ->assertForbidden()
            ->assertJsonPath('message', 'لا تملك صلاحية عرض جميع المستندات.');
    }
}
