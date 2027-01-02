<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Requests\EmployeeIndexRequest;
use App\Shared\Export\ExportColumn;
use App\Shared\Export\ExportDownload;
use App\Shared\Export\ExportFile;
use App\Shared\Export\ExportWriter;
use App\Shared\Services\AuditLogService;
use App\Shared\Support\AuditEventCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

class ExportDownloadTest extends TestCase
{
    use ReadsExports;
    use RefreshDatabase;

    private const URL = '/api/test-export?search=أحمد&per_page=10&page=2';

    /** This test's own, so that nothing else running can put a file there. */
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'export-test-'.Str::uuid();
        File::makeDirectory($this->folder);
        $this->app->bind(ExportWriter::class, fn (): ExportWriter => new ExportWriter($this->folder));

        Route::middleware(['api', 'auth:sanctum'])->get('/api/test-export', static fn (EmployeeIndexRequest $request, ExportDownload $download) => $download->send(
            new ExportFile('test', 'تقرير', 'تقرير', 'تقرير-2026.xlsx', null, true, [], [], [], [ExportColumn::text('أ', static fn (string $row): string => $row)], ['x', 'y']),
            $request,
            salary: true,
        ));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);

        parent::tearDown();
    }

    /** @return list<string> */
    private function onDisk(): array
    {
        return array_map(static fn (SplFileInfo $file): string => $file->getFilename(), File::allFiles($this->folder));
    }

    private function assertNothingLeft(): void
    {
        $this->assertSame([], $this->onDisk());
        $this->assertSame([], File::directories($this->folder));
    }

    public function test_each_file_is_on_record(): void
    {
        $user = $this->actingAsScopedUser([], ScopeType::Company, employeeId: Employee::factory()->named('سارة الأحمد')->create()->id);

        $file = $this->export(self::URL);

        $this->assertSame('تقرير-2026.xlsx', $file['name']);
        $this->assertStringContainsString('صدّره سارة الأحمد', $file['text']);
        $row = DB::table('audit_logs')->where('event', 'hr_report_exported')->sole();
        $this->assertSame($user->id, (int) $row->user_id);
        $this->assertSame(['report' => 'test', 'filters' => ['search' => true], 'rows' => 2, 'with_salary' => true, 'with_identity' => false], json_decode($row->new_values, true));
        $this->assertSame('تصدير تقرير إلى Excel: تقرير', $row->description);
        $this->assertSame('تصدير تقرير إلى Excel', AuditEventCatalogue::labelOf('hr_report_exported'));
        $this->assertContains('hr_report_exported', AuditEventCatalogue::eventsIn(['hr']));
        $this->assertNothingLeft();
    }

    /** The file's name is in a header that a page on another address may not read unless it is exposed. */
    public function test_a_browser_on_another_origin_may_read_the_files_name(): void
    {
        $this->actingAsScopedUser([], ScopeType::Company);

        $this->get(self::URL, ['Origin' => 'https://dashboard.example', 'Accept' => 'application/json'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Access-Control-Expose-Headers', 'Content-Disposition');
    }

    public function test_no_record_no_file(): void
    {
        $this->actingAsScopedUser([], ScopeType::Company);
        $this->mock(AuditLogService::class)->shouldReceive('logAction')->andThrow(new RuntimeException('no'));

        $response = $this->get(self::URL)->assertStatus(500);

        $this->assertStringNotContainsString('PK', substr((string) $response->getContent(), 0, 2));
        $this->assertNothingLeft();
    }

    /** The library builds the sheets in files of its own, with the pay in them. */
    public function test_a_file_that_fails_midway_leaves_nothing_on_the_disk(): void
    {
        $during = [];
        $column = ExportColumn::text('أ', function (string $row) use (&$during): string {
            $during = $this->onDisk();

            return $row === 'y' ? throw new RuntimeException('no') : $row;
        });

        try {
            app(ExportWriter::class)->bytes(new ExportFile('test', 'تقرير', 'تقرير', 'تقرير.xlsx', null, true, [], [], [], [$column], ['x', 'y']), 'سارة', now());
            $this->fail('It did not fail.');
        } catch (RuntimeException $failure) {
            $this->assertSame('no', $failure->getMessage());
        }

        $this->assertContains('sheet2.xml', $during);

        $this->assertNothingLeft();
    }
}
