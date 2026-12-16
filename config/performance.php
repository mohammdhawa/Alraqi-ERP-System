<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Performance evaluation
|--------------------------------------------------------------------------
|
| docs/superpowers/specs/2026-12-16-performance-evaluation-design.md.
|
| board_unit_code — مجلس الإدارة's unit (§7.1). Its members are المدير العام
| and the managers of the إدارات, so nobody is evaluated, reviewed or approved
| by it: the evaluation never climbs through it. HR's unit is not here: it is
| `leave.hr_unit_code`, as everywhere else.
|
*/

return [

    'board_unit_code' => env('PERFORMANCE_BOARD_UNIT_CODE', 'BOD'),

];
