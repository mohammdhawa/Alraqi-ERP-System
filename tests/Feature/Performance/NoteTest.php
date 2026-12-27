<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Models\PerformanceNote;
use App\Shared\Models\Attachment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Feature\Performance\Concerns\EntryFixtures;
use Tests\TestCase;

class NoteTest extends TestCase
{
    use EntryFixtures;
    use RefreshDatabase;

    private const CANNOT_WRITE = 'لا يمكنك كتابة ملاحظة عن هذا الموظف.';

    private const CANNOT_READ = 'لا يمكنك الاطلاع على ملاحظات هذا الموظف.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $more */
    private function write(string $as, string $about, string $on = '2027-03-20', array $more = []): TestResponse
    {
        Sanctum::actingAs($this->accountOf($this->people[$as]));

        return $this->postJson('/api/performance/notes', $more + ['employee_id' => $this->people[$about]->id, 'body' => "ملاحظة {$as}", 'noted_on' => $on]);
    }

    private function list(string $as, string $about, string $more = ''): TestResponse
    {
        Sanctum::actingAs($this->accountOf($this->people[$as]));

        return $this->getJson("/api/performance/notes?employee_id={$this->people[$about]->id}{$more}");
    }

    /** Move someone on a date, as HR would on that day. */
    private function move(Employee $employee, string $unit, string $on): void
    {
        $this->today($on);
        $employee->refresh()->update(['department_id' => $this->units[$unit]->id]);
        $this->today('2027-04-03');
    }

    public function test_a_manager_finds_their_people_with_or_without_an_account(): void
    {
        $names = function (string $as, string $more = ''): array {
            Sanctum::actingAs($this->accountOf($this->people[$as]));
            $ids = array_flip(array_map(static fn ($person): int => $person->id, $this->people));

            return array_map(static fn (array $row): string => $ids[$row['id']], $this->getJson("/api/performance/notes/people{$more}")->assertOk()->json('data'));
        };

        // staff and staff2 have no account: notes are about employees, not users.
        $this->assertEqualsCanonicalizing(['staff', 'staff2'], $names('headA1'));
        $this->assertEqualsCanonicalizing(['headA1', 'staff', 'staff2'], $names('headA'));
        $this->assertSame([], $names('staff'));
        $this->assertSame(['staff2'], $names('headA1', '?search='.$this->people['staff2']->employee_number));
        $this->assertSame($this->units['a1']->id, $this->getJson('/api/performance/notes/people')->json('data.0.department.id'));
    }

    public function test_a_large_team_is_listed_whole(): void
    {
        foreach (range(1, 55) as $i) {
            $this->person($this->units['a1']);
        }
        Sanctum::actingAs($this->accountOf($this->people['headA1']));

        // The picker filters in the browser: a cut list would hide people without saying so.
        $this->assertCount(57, $this->getJson('/api/performance/notes/people')->assertOk()->json('data'));
    }

    public function test_any_manager_above_writes(): void
    {
        $this->write('headA1', 'staff')->assertCreated()->assertJsonPath('message', 'تم حفظ الملاحظة.')
            ->assertJsonPath('data.employee.id', $this->people['staff']->id)
            ->assertJsonPath('data.author.id', $this->people['headA1']->id)
            ->assertJsonPath('data.noted_on', '2027-03-20')
            ->assertJsonPath('data.attachments', []);
        $this->write('headA', 'staff')->assertCreated();
        $this->write('gm', 'staff')->assertCreated();

        foreach ([['headB', 'staff'], ['staff2', 'staff'], ['staff', 'staff'], ['headA1', 'headA1'], ['headA1', 'headA']] as [$as, $about]) {
            $this->write($as, $about)->assertForbidden()->assertJsonPath('message', self::CANNOT_WRITE);
        }
        $this->assertSame(3, PerformanceNote::query()->count());
    }

    public function test_a_former_manager_may_still_speak(): void
    {
        $this->move($this->people['staff'], 'b', '2027-03-01');

        $this->write('headA1', 'staff', '2027-02-10')->assertCreated();
        $this->write('headB', 'staff', '2027-03-05')->assertCreated();
        $this->write('headA1', 'staff', '2027-04-02')->assertForbidden();
        $this->write('headB', 'staff', '2027-04-02')->assertCreated();
    }

    public function test_a_manager_counts_where_they_manage(): void
    {
        $this->write('gm', 'headB')->assertCreated();

        // The head of A is filed in the section under it: its head is not above them.
        $this->people['headA']->refresh()->update(['department_id' => $this->units['a1']->id]);
        $this->write('headA1', 'headA', '2027-04-02')->assertForbidden();
        $this->write('gm', 'headA', '2027-04-02')->assertCreated();
    }

    public function test_a_note_belongs_to_an_open_quarter(): void
    {
        $this->write('headA1', 'staff', '2027-04-04')->assertUnprocessable()->assertJsonPath('errors', ['noted_on' => ['لا تُكتب ملاحظة بتاريخ لم يأتِ.']]);
        $this->write('headA1', 'staff', '2026-12-31')->assertUnprocessable()->assertJsonPath('errors', ['noted_on' => ['لا تُكتب ملاحظة إلا عن هذا الربع أو الذي قبله.']]);
        $this->write('headA1', 'staff', '2027-01-01')->assertCreated();
        $this->write('headA1', 'staff', '2027-03-20', ['body' => ''])->assertUnprocessable()->assertJsonValidationErrors('body');

        $this->started();
        $this->write('headA1', 'staff')->assertCreated();
        $this->evaluationOf('staff')->update(['manager_submitted_at' => now()]);

        $this->write('headA1', 'staff')->assertUnprocessable()->assertJsonPath('message', 'رُفع تقييم هذا الربع، فلا تُضاف إليه ملاحظات.');
        $this->write('headA1', 'staff', '2027-04-02')->assertCreated();
        $this->write('headA1', 'staff2')->assertCreated();
    }

    public function test_notes_are_evidence_in_the_managers_part_only(): void
    {
        $this->scorer('clerk1');
        $this->write('headA', 'staff', '2027-03-20')->assertCreated();
        $this->write('headA1', 'staff', '2027-02-01')->assertCreated();
        $this->write('headA1', 'staff', '2027-04-02')->assertCreated();
        $this->write('headA1', 'staff2', '2027-03-20')->assertCreated();
        $this->started();
        $url = "/api/performance/evaluations/{$this->evaluationOf('staff')->id}/parts";

        Sanctum::actingAs($this->accountOf($this->people['headA1']));
        $notes = $this->getJson("{$url}/manager")->assertOk()->json('data.notes');
        $this->assertSame([['2027-03-20', 'ملاحظة headA'], ['2027-02-01', 'ملاحظة headA1']], array_map(static fn (array $note): array => [$note['noted_on'], $note['body']], $notes));

        Sanctum::actingAs($this->accountOf($this->people['clerk1']));
        $this->assertArrayNotHasKey('notes', $this->getJson("{$url}/hr")->assertOk()->json('data'));
    }

    public function test_the_employee_never_reads_a_note(): void
    {
        $this->write('headA1', 'staff', more: ['attachments' => [UploadedFile::fake()->create('ملف.pdf', 5, 'application/pdf')]])->assertCreated();
        $this->write('headA', 'headA1', more: ['attachments' => [UploadedFile::fake()->create('ملف.pdf', 5, 'application/pdf')]])->assertCreated();
        $this->started();

        foreach (['staff', 'headA1'] as $person) {
            $this->list($person, $person)->assertForbidden()->assertJsonPath('message', self::CANNOT_READ);
            $note = PerformanceNote::query()->where('employee_id', $this->people[$person]->id)->sole();
            $this->get("/api/performance/notes/{$note->id}/attachments/{$note->attachments()->sole()->id}")->assertForbidden();
        }
    }

    public function test_the_managers_above_read_everything_newest_first(): void
    {
        $this->write('headA1', 'staff', '2027-02-01');
        $this->write('headA', 'staff', '2027-03-20');
        $this->write('gm', 'staff', '2027-04-02');

        foreach (['headA1', 'headA', 'gm'] as $manager) {
            $this->assertSame(['ملاحظة gm', 'ملاحظة headA', 'ملاحظة headA1'], array_column($this->list($manager, 'staff')->assertOk()->json('data'), 'body'));
        }
        $this->assertSame(['ملاحظة headA', 'ملاحظة headA1'], array_column($this->list('headA1', 'staff', '&year=2027&quarter=1')->json('data'), 'body'));
        $this->assertSame([], $this->list('headB', 'staff')->assertOk()->json('data'));
        $this->getJson('/api/performance/notes')->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->getJson("/api/performance/notes?employee_id={$this->people['staff']->id}&quarter=1")->assertUnprocessable()->assertJsonValidationErrors('year');
    }

    public function test_an_author_who_moved_reads_only_their_own(): void
    {
        $this->write('headA1', 'staff', '2027-02-10')->assertCreated();
        $this->write('headA', 'staff', '2027-02-11')->assertCreated();
        $this->move($this->people['staff'], 'b', '2027-04-01');
        $this->write('headB', 'staff', '2027-04-02')->assertCreated();

        $this->assertSame(['ملاحظة headA1'], array_column($this->list('headA1', 'staff')->json('data'), 'body'));
        $this->assertSame(3, $this->list('headB', 'staff')->json('meta.total'));
    }

    public function test_a_file_goes_with_its_note(): void
    {
        $file = UploadedFile::fake()->create('محضر.pdf', 12, 'application/pdf');
        $note = $this->write('headA1', 'staff', more: ['attachments' => [$file]])->assertCreated()->json('data');
        $this->assertSame(['محضر.pdf', 'application/pdf'], [$note['attachments'][0]['name'], $note['attachments'][0]['mime_type']]);
        $other = $this->write('headA1', 'staff2', more: ['attachments' => [$file]])->json('data');
        $attachment = $note['attachments'][0]['id'];

        $this->get("/api/performance/notes/{$note['id']}/attachments/{$attachment}")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get("/api/performance/notes/{$note['id']}/attachments/{$other['attachments'][0]['id']}")->assertNotFound();
        Sanctum::actingAs($this->accountOf($this->people['headB']));
        $this->get("/api/performance/notes/{$note['id']}/attachments/{$attachment}")->assertForbidden();

        $this->write('headA1', 'staff', more: ['attachments' => [UploadedFile::fake()->create('برنامج.exe', 5)]])->assertUnprocessable();
    }

    public function test_the_evaluator_opens_the_files_after_their_post_changes(): void
    {
        $file = UploadedFile::fake()->create('محضر.pdf', 12, 'application/pdf');
        $note = $this->write('headA', 'staff', more: ['attachments' => [$file]])->json('data');
        $this->started();
        $this->units['a1']->update(['manager_id' => null]);

        Sanctum::actingAs($this->accountOf($this->people['headA1']));
        $this->get("/api/performance/notes/{$note['id']}/attachments/{$note['attachments'][0]['id']}")->assertOk();
    }

    public function test_a_failed_save_leaves_no_file(): void
    {
        $count = 0;
        Attachment::creating(function () use (&$count): void {
            if (++$count === 2) {
                throw new RuntimeException('القرص ممتلئ');
            }
        });
        $file = UploadedFile::fake()->create('محضر.pdf', 12, 'application/pdf');

        $this->write('headA1', 'staff', more: ['attachments' => [$file, $file]])->assertServerError();

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([0, 0], [PerformanceNote::query()->count(), Attachment::query()->count()]);
        Attachment::flushEventListeners();
        Attachment::clearBootedModels();
    }

    public function test_a_body_never_reaches_the_audit_log(): void
    {
        $this->write('headA1', 'staff', more: ['body' => 'كلام سرّي'])->assertCreated();

        foreach (DB::table('audit_logs')->get() as $row) {
            $this->assertNotSame('performance_note', $row->auditable_type);
            foreach ([$row->old_values, $row->new_values] as $values) {
                $this->assertStringNotContainsString('سرّي', json_encode(json_decode((string) $values, true), JSON_UNESCAPED_UNICODE));
            }
        }
    }

    public function test_whoever_opens_the_evaluation_in_full_opens_its_notes_files(): void
    {
        $this->started();
        $reader = $this->person($this->units['hr']);
        $this->grant($this->accountOf($reader), 'performance.evaluations.view', $this->units['a']);
        $note = $this->write('headA1', 'staff', more: ['attachments' => [UploadedFile::fake()->image('دليل.png')]])->assertCreated()->json('data');
        $url = "/api/performance/notes/{$note['id']}/attachments/{$note['attachments'][0]['id']}";

        Sanctum::actingAs($this->accountOf($reader));
        $this->get($url)->assertOk();
        $this->getJson("/api/performance/evaluations/{$this->evaluationOf('staff')->id}")->assertOk()->assertJsonPath('data.notes.0.id', $note['id']);

        // Withheld from whoever may still enter, and from another unit's reader.
        $this->scorer('clerk1');
        $this->grant($this->accountOf($this->people['clerk1']), 'performance.evaluations.view');
        Sanctum::actingAs($this->accountOf($this->people['clerk1']));
        $this->getJson($url)->assertForbidden();
        $other = $this->person($this->units['hr']);
        $this->grant($this->accountOf($other), 'performance.evaluations.view', $this->units['b']);
        Sanctum::actingAs($this->accountOf($other));
        $this->getJson($url)->assertForbidden();
    }
}
