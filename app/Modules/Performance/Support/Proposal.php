<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

/** What the system proposes for one criterion of one evaluation, and the figures it read. */
final readonly class Proposal
{
    /**
     * @param  ?int  $score  null when there is nothing to propose
     * @param  array<string, mixed>  $figures
     * @param  bool  $applicable  false: the criterion is «غير متاح» by itself (fewer than three tasks)
     */
    public function __construct(
        public ?int $score,
        public array $figures,
        public bool $applicable = true,
    ) {}
}
