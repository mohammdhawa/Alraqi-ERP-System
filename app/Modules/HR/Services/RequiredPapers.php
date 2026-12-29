<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Documents\Enums\DocumentStatus;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\PaperState;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Models\EmployeePaperRequirement;
use App\Modules\HR\Models\EmployeePaperUpload;
use App\Shared\Services\AuditLogService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The papers HR requires, and where each employee stands with them (employee
 * file design §6). States are worked out here when read, so a change to the
 * list changes everyone's at once.
 */
class RequiredPapers
{
    public function __construct(
        private readonly AttendanceCalendar $calendar,
        private readonly AuditLogService $audit,
    ) {}

    /** @return Collection<int, EmployeePaperRequirement> by type, with their titles */
    public function list(): Collection
    {
        return EmployeePaperRequirement::query()->with(['jobTitles' => static fn ($titles) => $titles->orderBy('job_titles.id')])->orderBy('type')->get();
    }

    /**
     * What each must have and where it stands, by type. Someone who has left
     * needs nothing. The caller leaves out the types a reader may not read.
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<int, list<array{type: EmployeeDocumentType, state: PaperState}>> by employee id
     */
    public function statesOf(Collection $employees): array
    {
        $lines = $this->list()->map(static fn (EmployeePaperRequirement $line): array => [
            'type'   => $line->type,
            'titles' => $line->for_everyone ? null : $line->jobTitles->modelKeys(),
        ]);
        $ids = $employees->modelKeys();
        $types = $lines->pluck('type')->all();
        $today = $this->calendar->today();

        // Employee id, then type → whether one of them is still valid.
        $held = [];
        $papers = $lines->isEmpty() ? [] : EmployeeDocument::query()->current()
            ->whereIn('employee_id', $ids)->whereIn('type', $types)->with('document')
            ->get(['id', 'employee_id', 'type', 'expires_at', 'replaced_by_id', 'document_id']);

        foreach ($papers as $paper) {
            // One they refused to sign is on the record, and is not the paper.
            if ($paper->document?->status !== DocumentStatus::Refused) {
                $held[$paper->employee_id][$paper->type->value] = ($held[$paper->employee_id][$paper->type->value] ?? false)
                    || $paper->expiryOn($today) !== 'expired';
            }
        }

        $waiting = [];
        $uploads = $lines->isEmpty() ? [] : EmployeePaperUpload::query()->waiting()
            ->whereIn('employee_id', $ids)->whereIn('type', $types)->get(['id', 'employee_id', 'type']);

        foreach ($uploads as $upload) {
            $waiting[$upload->employee_id][$upload->type->value] = true;
        }

        $states = [];

        foreach ($employees as $employee) {
            $id = (int) $employee->getKey();
            $states[$id] = [];

            foreach ($lines as ['type' => $type, 'titles' => $titles]) {
                if (! $employee->status->isEmployed() || ($titles !== null && ! in_array((int) $employee->job_title_id, $titles, true))) {
                    continue;
                }

                $valid = $held[$id][$type->value] ?? null;
                $states[$id][] = ['type' => $type, 'state' => match (true) {
                    $valid === true                      => PaperState::Present,
                    isset($waiting[$id][$type->value])   => PaperState::Waiting,
                    $valid === false                     => PaperState::Expired,
                    default                              => PaperState::Missing,
                }];
            }
        }

        return $states;
    }

    /**
     * The whole list, as given: a line left out is no longer required.
     *
     * @param  list<array{type: int, for_everyone: bool, job_title_ids?: list<int>}>  $lines  validated
     */
    public function save(array $lines): void
    {
        DB::transaction(function () use ($lines): void {
            EmployeePaperRequirement::query()->whereNotIn('type', array_column($lines, 'type'))->get()->each->delete();

            foreach ($lines as $line) {
                $requirement = EmployeePaperRequirement::query()->updateOrCreate(
                    ['type' => $line['type']],
                    ['for_everyone' => $line['for_everyone']],
                );
                $before = $requirement->jobTitles()->pluck('job_titles.id')->sort()->values()->all();
                $changes = $requirement->jobTitles()->sync($line['for_everyone'] ? [] : $line['job_title_ids']);

                // A pivot has no trail of its own.
                if (array_filter($changes) !== []) {
                    $this->audit->log(
                        event: 'updated',
                        auditable: $requirement,
                        oldValues: ['job_title_ids' => $before],
                        newValues: ['job_title_ids' => $requirement->jobTitles()->pluck('job_titles.id')->sort()->values()->all()],
                    );
                }
            }
        });
    }
}
