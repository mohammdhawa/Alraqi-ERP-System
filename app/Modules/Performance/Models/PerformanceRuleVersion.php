<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\Performance\Models\Concerns\TakesEffectByQuarter;
use App\Modules\Performance\Support\PerformanceRules;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Model;

/** The company's rules from one quarter on (evaluation design §6.2). */
class PerformanceRuleVersion extends Model
{
    use HasAuditLog;
    use TakesEffectByQuarter;

    protected $fillable = ['effective_from', 'rules', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['rules' => 'array'];
    }

    public function rules(): PerformanceRules
    {
        return PerformanceRules::fromArray($this->getAttribute('rules'));
    }
}
