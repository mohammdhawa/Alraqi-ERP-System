<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Documents\Enums\DocumentKind;
use App\Modules\Documents\Enums\DocumentOrigin;
use App\Modules\Documents\Enums\DocumentStatus;
use App\Modules\Documents\Models\Document;
use App\Modules\HR\Enums\WarningCriterion;
use App\Modules\HR\Models\EmployeeWarning;
use App\Modules\HR\Models\WarningType;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\PerformanceScore;
use App\Modules\Performance\Models\PerformanceTemplateVersion;
use App\Modules\Performance\Support\Weights;
use App\Modules\Tasks\Enums\SubmissionOutcome;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\TaskSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\EntryFixtures;
use Tests\TestCase;

class PartTest extends TestCase
{
    use EntryFixtures;
    use RefreshDatabase;

    private const CANNOT_OPEN = 'لا يمكنك فتح هذا التقييم.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        $this->scorer('clerk1');
        $this->started();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    private function url(string $of, string $part): string
    {
        return "/api/performance/evaluations/{$this->evaluationOf($of)->id}/parts/{$part}";
    }

    private function read(string $as, string $of, string $part): TestResponse
    {
        Sanctum::actingAs($this->accountOf($this->people[$as]));

        return $this->getJson($this->url($of, $part));
    }

    /** @param  array<string, mixed>  $body */
    private function draft(string $as, string $of, string $part, array $body): TestResponse
    {
        Sanctum::actingAs($this->accountOf($this->people[$as]));

        return $this->putJson($this->url($of, $part), $body);
    }

    /** @return array<string, mixed> the criterion's row in a response */
    private function criterion(TestResponse $response, int $criterion): array
    {
        return collect($response->json('data.criteria'))->firstWhere('criterion', $criterion);
    }

    public function test_the_evaluator_reads_their_part_with_its_proposal(): void
    {
        $staff = $this->people['staff'];
        $this->tasksOnTime($staff, 4);
        $this->dueTask($staff, '2027-03-10', status: TaskStatus::Submitted);

        $response = $this->read('headA1', 'staff', 'manager')->assertOk()
            ->assertJsonPath('data.part', 'manager')
            ->assertJsonPath('data.submitted', false)
            ->assertJsonPath('data.submitted_by', null)
            ->assertJsonPath('data.can_enter', true)
            ->assertJsonPath('data.cycle.label', 'الربع الأول 2027')
            ->assertJsonPath('data.due_on', '2027-04-13')
            ->assertJsonPath('data.late', false)
            ->assertJsonPath('data.employee.id', $staff->id)
            ->assertJsonPath('data.unit.id', $this->units['a1']->id)
            ->assertJsonPath('data.employed_from', '2027-01-01')
            ->assertJsonPath('data.training_need', null);

        $this->assertSame([2, 3, 4, 5, 7, 8], array_column($response->json('data.criteria'), 'criterion'));
        $tasks = $this->criterion($response, 3);
        $this->assertSame(['03', 'المهام والإنتاج', 30, true, 3, null, false, null], [
            $tasks['code'], $tasks['label'], $tasks['weight'], $tasks['applicable'], $tasks['proposed'], $tasks['score'], $tasks['not_available'], $tasks['reason'],
        ]);
        $this->assertSame([5, 4, 1], [$tasks['figures']['counted'], $tasks['figures']['on_time'], $tasks['figures']['pending_review']]);
        $this->assertCount(5, $tasks['evidence']);
        // Those waiting on a review come first (§8.2), though the latest due.
        $this->assertSame([true, false], [$tasks['evidence'][0]['pending_review'], $tasks['evidence'][1]['pending_review']]);
        $this->assertNull($this->criterion($response, 5)['proposed']);
    }

    public function test_hr_reads_its_part(): void
    {
        $this->attend($this->people['staff'], ['2027-01-05']);

        $response = $this->read('clerk1', 'staff', 'hr')->assertOk()->assertJsonPath('data.part', 'hr');

        $this->assertSame([1, 2, 6], array_column($response->json('data.criteria'), 'criterion'));
        $attendance = $this->criterion($response, 1);
        $this->assertSame([4, 1], [$attendance['proposed'], $attendance['figures']['absences']]);
        $this->assertSame([['date' => '2027-01-05', 'kind' => 'absent', 'minutes' => null]], $attendance['figures']['days']);
        $this->assertArrayNotHasKey('training_need', $response->json('data'));
    }

    public function test_each_part_hides_the_other(): void
    {
        $this->draft('clerk1', 'staff', 'hr', ['scores' => [2 => ['score' => 2, 'reason' => 'سرّ الموارد']]])->assertOk();
        $this->draft('headA1', 'staff', 'manager', ['scores' => [2 => ['score' => 5, 'reason' => 'سرّ المدير']], 'training_need' => 'تدريب خاص'])->assertOk();

        $manager = $this->read('headA1', 'staff', 'manager');
        $this->assertSame([5, 'سرّ المدير'], [$this->criterion($manager, 2)['score'], $this->criterion($manager, 2)['reason']]);
        $hr = $this->read('clerk1', 'staff', 'hr');
        $this->assertSame([2, 'سرّ الموارد'], [$this->criterion($hr, 2)['score'], $this->criterion($hr, 2)['reason']]);

        $text = static fn (TestResponse $response): string => json_encode($response->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('سرّ الموارد', $text($manager));
        $this->assertStringNotContainsString('سرّ المدير', $text($hr));
        $this->assertStringNotContainsString('تدريب خاص', $text($hr));

        $this->read('clerk1', 'staff', 'manager')->assertForbidden()->assertJsonPath('message', self::CANNOT_OPEN);
        $this->read('headA1', 'staff', 'hr')->assertForbidden();
    }

    public function test_nobody_reaches_their_own_evaluation(): void
    {
        $this->scorer('headA1');
        $this->scorer('hrHead');
        foreach (['2027-04-03', '2027-04-14'] as $date) {
            $this->today($date);
            foreach (['staff', 'headA1', 'clerk1', 'hrHead', 'headB'] as $person) {
                foreach (['manager', 'hr'] as $part) {
                    $this->read($person, $person, $part)->assertForbidden()->assertJsonPath('message', self::CANNOT_OPEN);
                    $this->draft($person, $person, $part, ['scores' => [2 => ['score' => 5]]])->assertForbidden()->assertJsonPath('message', self::CANNOT_OPEN);
                }
            }
        }
        $this->assertSame(0, PerformanceScore::query()->count());
    }

    public function test_the_general_manager_reads_hr_managers_whole_part(): void
    {
        $response = $this->read('gm', 'hrHead', 'manager')->assertOk();

        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8], array_column($response->json('data.criteria'), 'criterion'));
        $this->assertSame(1, $this->criterion($response, 1)['proposed']);
        $this->assertFalse($this->criterion($response, 3)['applicable']);
    }

    public function test_a_draft_is_saved_unchecked_and_by_criterion(): void
    {
        $this->draft('headA1', 'staff', 'manager', ['scores' => [4 => ['score' => 5]], 'training_need' => 'قيادة'])
            ->assertOk()->assertJsonPath('message', 'تم حفظ المسودة.')->assertJsonPath('data.training_need', 'قيادة');

        $second = $this->draft('headA1', 'staff', 'manager', ['scores' => [5 => ['not_available' => true], 7 => ['reason' => 'أكتب السبب أولاً']]])
            ->assertOk()->assertJsonPath('data.training_need', 'قيادة');
        $this->assertSame(5, $this->criterion($second, 4)['score']);
        $this->assertTrue($this->criterion($second, 5)['not_available']);
        $this->assertSame('أكتب السبب أولاً', $this->criterion($second, 7)['reason']);

        $third = $this->draft('headA1', 'staff', 'manager', ['scores' => [4 => ['score' => null], 5 => ['score' => 3]], 'training_need' => null])
            ->assertOk()->assertJsonPath('data.training_need', null);
        $this->assertNull($this->criterion($third, 4)['score']);
        $this->assertSame([3, false], [$this->criterion($third, 5)['score'], $this->criterion($third, 5)['not_available']]);
        $this->assertSame([5, 7], PerformanceScore::query()->orderBy('criterion')->get()->map(fn (PerformanceScore $row): int => $row->criterion->value)->all());
        $this->assertSame([$this->people['headA1']->id], PerformanceScore::query()->distinct()->pluck('entered_by')->all());
    }

    public function test_a_draft_refuses_what_can_never_be_a_score(): void
    {
        foreach ([6, 0, 2.5, '4x'] as $score) {
            $this->draft('headA1', 'staff', 'manager', ['scores' => [4 => ['score' => $score]]])->assertUnprocessable()->assertJsonValidationErrors('scores.4.score');
        }
        $this->draft('headA1', 'staff', 'manager', ['scores' => [4 => ['score' => 3, 'not_available' => true]]])
            ->assertUnprocessable()->assertJsonPath('errors', ['scores.4' => ['اختر درجة أو «غير متاح»، لا الاثنين.']]);

        $notHere = 'هذا المعيار ليس في هذا الجزء.';
        $this->draft('headA1', 'staff', 'manager', ['scores' => [1 => ['score' => 3], 9 => ['score' => 3]]])
            ->assertUnprocessable()->assertJsonPath('errors', ['scores.1' => [$notHere], 'scores.9' => [$notHere]]);
        $this->draft('clerk1', 'staff', 'hr', ['training_need' => 'قيادة'])
            ->assertUnprocessable()->assertJsonPath('errors', ['training_need' => ['الاحتياج التدريبي يكتبه المدير في جزئه.']]);

        PerformanceTemplateVersion::query()->update(Weights::columns([3 => 90, 5 => 10] + array_fill(1, 8, 0)));
        $this->draft('headA1', 'staff', 'manager', ['scores' => [4 => ['score' => 3]]])
            ->assertUnprocessable()->assertJsonPath('errors', ['scores.4' => [$notHere]]);
        $this->assertSame(0, PerformanceScore::query()->count());
    }

    public function test_evidence_goes_to_its_criterion(): void
    {
        $staff = $this->people['staff'];
        foreach ([['مخالفة سلوك', WarningCriterion::Conduct], ['مخالفة سلامة', WarningCriterion::Safety], ['تأخر متكرر', WarningCriterion::Attendance]] as [$name, $criterion]) {
            $type = WarningType::create(['name' => $name, 'criterion' => $criterion]);
            EmployeeWarning::create(['employee_id' => $staff->id, 'type' => $name, 'warning_type_id' => $type->id, 'issued_on' => '2027-02-01', 'number' => 'ك-7', 'notes' => 'ملاحظات سرية']);
        }
        EmployeeWarning::create(['employee_id' => $staff->id, 'type' => 'قديم بلا نوع', 'issued_on' => '2027-02-01']);
        EmployeeWarning::create(['employee_id' => $staff->id, 'type' => 'قبل الربع', 'warning_type_id' => WarningType::query()->first()->id, 'issued_on' => '2026-12-31']);

        $returned = $this->dueTask($staff, '2027-02-10', doneOn: '2027-02-10');
        $this->dueTask($staff, '2027-02-11', doneOn: '2027-02-11');
        foreach (range(1, 2) as $time) {
            TaskSubmission::create(['task_id' => $returned->id, 'submitted_by' => $staff->id, 'submitted_at' => now(), 'submitted_on' => '2027-02-09', 'outcome' => SubmissionOutcome::Returned, 'return_reason' => 'ناقص']);
        }
        $this->document('تعميم مرفوض', DocumentStatus::Refused, '2027-03-31 20:00:00');
        $this->document('بعد الربع', DocumentStatus::AwaitingSignature, '2027-04-01 08:00:00');

        $manager = $this->read('headA1', 'staff', 'manager')->assertOk();
        $this->assertSame([['type' => 'مخالفة سلوك', 'issued_on' => '2027-02-01', 'number' => 'ك-7']], $this->criterion($manager, 2)['evidence']);
        $this->assertSame(['مخالفة سلامة'], array_column($this->criterion($manager, 8)['evidence'], 'type'));
        $this->assertSame([[$returned->id, 2]], array_map(fn (array $row): array => [$row['id'], $row['returns']], $this->criterion($manager, 4)['evidence']));
        $this->assertStringNotContainsString('ملاحظات سرية', json_encode($manager->json(), JSON_UNESCAPED_UNICODE));

        $hr = $this->read('clerk1', 'staff', 'hr')->assertOk();
        $this->assertSame(['مخالفة سلوك'], array_column($this->criterion($hr, 2)['evidence'], 'type'));
        $documents = $this->criterion($hr, 6)['evidence'];
        $this->assertSame([['تعميم مرفوض', 6, 'مرفوض من الموظف']], array_map(fn (array $row): array => [$row['title'], $row['status'], $row['status_label']], $documents));
        $this->assertSame([], $this->criterion($hr, 1)['evidence']);
    }

    private function document(string $title, DocumentStatus $status, string $sentAt): void
    {
        Document::create([
            'kind'             => DocumentKind::ToEmployee, 'origin' => DocumentOrigin::cases()[0], 'title' => $title, 'status' => $status,
            'creator_id'       => $this->people['hrHead']->id, 'creator_unit_id' => $this->units['hr']->id,
            'register_unit_id' => $this->units['hr']->id, 'recipient_id' => $this->people['staff']->id,
            'sent_at'          => $sentAt, 'folder' => fake()->uuid(),
        ]);
    }

    public function test_a_submitted_part_takes_no_draft(): void
    {
        $this->evaluationOf('staff')->update(['manager_submitted_at' => now(), 'manager_submitted_by' => $this->people['headA1']->id]);

        $this->draft('headA1', 'staff', 'manager', ['scores' => [4 => ['score' => 3]]])
            ->assertUnprocessable()->assertJsonPath('message', 'رُفع هذا الجزء، فلا يُعدَّل.');
        $this->read('headA1', 'staff', 'manager')->assertOk()
            ->assertJsonPath('data.can_enter', false)
            ->assertJsonPath('data.submitted', true)
            ->assertJsonPath('data.submitted_by.id', $this->people['headA1']->id);
    }

    public function test_an_evaluation_not_in_entry_is_closed(): void
    {
        $this->evaluationOf('staff')->update(['status' => EvaluationStatus::NotIssued]);

        $this->draft('headA1', 'staff', 'manager', ['scores' => [4 => ['score' => 3]]])
            ->assertUnprocessable()->assertJsonPath('message', 'هذا التقييم ليس في مرحلة الإدخال.');
        $this->read('headA1', 'staff', 'manager')->assertOk()->assertJsonPath('data.can_enter', false);
    }

    public function test_no_score_reaches_the_audit_log(): void
    {
        $this->draft('headA1', 'staff', 'manager', ['scores' => [4 => ['score' => 5, 'reason' => 'سبب سرّي']], 'training_need' => 'احتياج سرّي'])->assertOk();

        $logged = DB::table('audit_logs')->get()
            ->map(static fn (object $row): string => json_encode(array_map(static fn ($value) => is_string($value) ? (json_decode($value, true) ?? $value) : $value, (array) $row), JSON_UNESCAPED_UNICODE))
            ->implode(' ');
        $this->assertNotSame('', $logged);
        $this->assertStringNotContainsString('سرّي', $logged);
    }
}
