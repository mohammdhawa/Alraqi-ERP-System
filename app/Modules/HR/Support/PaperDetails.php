<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Models\EmployeePaperUpload;

/** What is said of a paper, whoever says it (employee file design §4). */
final readonly class PaperDetails
{
    public function __construct(
        public EmployeeDocumentType $type,
        public ?string $title,
        public ?string $issuer,
        public ?string $issuedAt,
        public ?string $expiresAt,
    ) {}

    /** @param  array<string, mixed>  $data  validated by `PaperRules::details()` */
    public static function from(array $data): self
    {
        return new self(
            EmployeeDocumentType::from((int) $data['type']),
            $data['title'] ?? null,
            $data['issuer'] ?? null,
            $data['issued_at'] ?? null,
            $data['expires_at'] ?? null,
        );
    }

    /**
     * What a request that changes some of a paper's details asks for in full:
     * what it does not send is as the paper has it. A paper untitled when it
     * was sent carries its type's name, which is no title once the type changes,
     * and a date it has is none once its type takes no date.
     *
     * @param  array<string, mixed>  $sent
     * @return array<string, mixed> not validated yet
     */
    public static function completed(array $sent, EmployeeDocument|EmployeePaperUpload $paper): array
    {
        $input = [...self::inputOf($paper), ...$sent];

        if (is_numeric($input['type']) && (int) $input['type'] !== $paper->type->value && $input['title'] === $paper->type->label()) {
            $input['title'] = null;
        }

        $type = is_numeric($input['type']) ? EmployeeDocumentType::tryFrom((int) $input['type']) : null;

        if ($type?->hasExpiry() === false && ! array_key_exists('expires_at', $sent)) {
            $input['expires_at'] = null;
        }

        return $input;
    }

    /** @return array<string, mixed> */
    private static function inputOf(EmployeeDocument|EmployeePaperUpload $paper): array
    {
        return [
            'type'       => $paper->type->value,
            'title'      => $paper->title,
            'issuer'     => $paper->issuer,
            'issued_at'  => $paper->issued_at?->toDateString(),
            'expires_at' => $paper->expires_at?->toDateString(),
        ];
    }

    /** @return array<string, mixed> the columns, the same on the record and on an upload */
    public function columns(): array
    {
        return [
            'type'       => $this->type,
            'title'      => $this->title ?? $this->type->label(),
            'issuer'     => $this->issuer,
            'issued_at'  => $this->issuedAt,
            'expires_at' => $this->expiresAt,
        ];
    }
}
