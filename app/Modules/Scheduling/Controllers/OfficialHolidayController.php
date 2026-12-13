<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Controllers;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Scheduling\Models\OfficialHoliday;
use App\Modules\Scheduling\Requests\OfficialHolidayRequest;
use App\Modules\Scheduling\Requests\OfficialHolidaysIndexRequest;
use App\Modules\Scheduling\Resources\OfficialHolidayResource;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * The official holiday calendar (tasks design §10). Anyone signed in reads it
 * (the app shows a holiday on the person's own days); `holidays.manage` writes.
 * A change derives nothing stored again: reports relabel the days when read.
 */
class OfficialHolidayController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly AttendanceCalendar $calendar) {}

    public function index(OfficialHolidaysIndexRequest $request): JsonResponse
    {
        $year = substr($this->calendar->today(), 0, 4);
        $from = (string) ($request->validated('from') ?? "{$year}-01-01");
        $to = (string) ($request->validated('to') ?? "{$year}-12-31");

        $page = OfficialHoliday::query()->overlapping($from, $to)
            ->orderBy('starts_on')->orderBy('id')
            ->paginate($this->perPage($request, 100));

        return $this->paginated(OfficialHolidayResource::collection($page), extra: ['from' => $from, 'to' => $to]);
    }

    public function store(OfficialHolidayRequest $request): JsonResponse
    {
        $holiday = OfficialHoliday::create([...$request->validated(), 'created_by' => $request->user()?->id]);

        return $this->created(new OfficialHolidayResource($holiday), 'تمت إضافة العطلة.');
    }

    public function update(OfficialHolidayRequest $request, OfficialHoliday $holiday): JsonResponse
    {
        $holiday->update($request->validated());

        return $this->success(new OfficialHolidayResource($holiday->fresh()), 'تم تعديل العطلة.');
    }

    public function destroy(OfficialHoliday $holiday): JsonResponse
    {
        $holiday->delete();

        return $this->success(message: 'تم حذف العطلة.');
    }
}
