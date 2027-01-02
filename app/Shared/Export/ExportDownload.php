<?php

declare(strict_types=1);

namespace App\Shared\Export;

use App\Shared\Services\AuditLogService;
use App\Shared\Support\Actor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Hands an ExportFile to whoever asked, and puts it on record (design §6.5).
 *
 * THE RECORD COMES FIRST: an audit row that cannot be written throws, and
 * nobody leaves with a file nobody knows about. The file is whole before a
 * byte is sent, and its copy on the disk is gone by then.
 *
 * ⚠️ THE RECORD IS ABOUT THE FILE, NEVER ABOUT A PERSON. The row has no target,
 * so anyone who reads the audit log reads its values: the log asks a module's
 * permission only for a row about one of its records. It says that people were
 * searched for, not who.
 */
final class ExportDownload
{
    /** The filters that name someone (FiltersPeople). */
    private const PEOPLE = ['search', 'employee_id', 'employee_ids'];

    public function __construct(
        private readonly ExportWriter $writer,
        private readonly AuditLogService $audit,
    ) {}

    /** $salary and $identity: whether the file has those columns. */
    public function send(ExportFile $file, FormRequest $request, bool $salary = false, bool $identity = false): Response
    {
        $bytes = $this->writer->bytes($file, (string) (Actor::of($request->user())['name'] ?? ''), now(config('attendance.timezone')));

        $filters = array_diff_key($request->validated(), ['page' => 1, 'per_page' => 1]);
        foreach (self::PEOPLE as $who) {
            if (array_key_exists($who, $filters)) {
                $filters[$who] = ! blank($filters[$who]);
            }
        }

        $this->audit->logAction('hr_report_exported', "تصدير تقرير إلى Excel: {$file->title}", [
            'report'  => $file->key,
            'filters' => $filters,
            ...($file->countOnRecord ? ['rows' => count($file->rows)] : []),
            // Not `salary`: the audit log blanks a value under that name.
            'with_salary'   => $salary,
            'with_identity' => $identity,
        ]);

        return new Response($bytes, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $file->fileName, 'report.xlsx'),
            'Content-Length'      => (string) strlen($bytes),
            'Cache-Control'       => 'private, no-store',
        ]);
    }
}
