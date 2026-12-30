<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

use App\Modules\HR\Resources\EmployeeResource;

/**
 * EmployeeDocumentType — نوع الوثيقة
 *
 * What a file attached to an employee actually is. The first four are the
 * images the new-hire intake form collects on every hire; the rest are what the
 * HR folder already holds on paper.
 *
 * ⚠️ A PHOTOGRAPH IS THE FIELD IT SHOWS. A payment account's is the account
 * number and an identity card's the identity number, so such types read only
 * through the grant that shows the column (`readsThroughSalary()`,
 * `readsThroughIdentity()`; phase-1.5-foundation-truth-up.md §6.2, employee
 * file design §8). The type existing here is not the gate: `PaperReach` is.
 */
enum EmployeeDocumentType: int
{
    case IdFront               = 1;   // صورة الهوية - الوجه
    case IdBack                = 2;   // صورة الهوية - الظهر
    case GraduationCertificate = 3;   // الشهادة العلمية
    case ShamCash              = 4;   // صورة حساب الشام كاش
    case PersonalPhoto         = 5;   // الصورة الشخصية
    case Cv                    = 6;   // السيرة الذاتية
    case Contract              = 7;   // عقد العمل
    case Other                 = 8;   // أخرى
    case AppointmentDecision   = 9;   // قرار تعيين
    case PromotionDecision     = 10;  // قرار ترقية
    case WorkCertificate       = 11;  // شهادة عمل
    case Warning               = 12;  // إنذار
    case Passport              = 13;  // جواز السفر
    case ExperienceCertificate = 14;  // شهادة خبرة
    case CourseCertificate     = 15;  // شهادة دورة

    /**
     * Arabic display name.
     */
    public function label(): string
    {
        return match ($this) {
            self::IdFront               => 'صورة الهوية - الوجه',
            self::IdBack                => 'صورة الهوية - الظهر',
            self::GraduationCertificate => 'الشهادة العلمية',
            self::ShamCash              => 'صورة حساب الشام كاش',
            self::PersonalPhoto         => 'الصورة الشخصية',
            self::Cv                    => 'السيرة الذاتية',
            self::Contract              => 'عقد العمل',
            self::Other                 => 'أخرى',
            self::AppointmentDecision   => 'قرار تعيين',
            self::PromotionDecision     => 'قرار ترقية',
            self::WorkCertificate       => 'شهادة عمل',
            self::Warning               => 'إنذار',
            self::Passport              => 'جواز السفر',
            self::ExperienceCertificate => 'شهادة خبرة',
            self::CourseCertificate     => 'شهادة دورة',
        };
    }

    /**
     * Whether this kind of document is a payment instrument, and so reads
     * through the same gate as the salary fields (C11).
     */
    public function isPaymentInstrument(): bool
    {
        return $this === self::ShamCash;
    }

    /**
     * Whether this kind of document reads only for a caller whose
     * hr.employees.viewSalary grant reaches the employee: a payment account,
     * and the papers that state pay (contract, appointment, promotion).
     */
    public function readsThroughSalary(): bool
    {
        return match ($this) {
            self::ShamCash, self::Contract, self::AppointmentDecision, self::PromotionDecision => true,
            default => false,
        };
    }

    /**
     * Whether this kind of document reads only for a caller whose
     * hr.employees.viewIdentity grant reaches the employee, as `national_id`.
     */
    public function readsThroughIdentity(): bool
    {
        return match ($this) {
            self::IdFront, self::IdBack, self::Passport => true,
            default => false,
        };
    }

    /**
     * Whether a person has one current paper of this kind, so that a new one
     * replaces it (employee file design §4.1).
     */
    public function hasOneCopy(): bool
    {
        return match ($this) {
            self::IdFront, self::IdBack, self::Passport, self::ShamCash, self::PersonalPhoto, self::Cv => true,
            default => false,
        };
    }

    /** Whether the kind alone does not say which paper it is. */
    public function needsTitle(): bool
    {
        return match ($this) {
            self::GraduationCertificate, self::ExperienceCertificate, self::CourseCertificate, self::Other => true,
            default => false,
        };
    }

    /** Whether it has a last day of its own. When a contract ends is said by `EmployeeContract` (contracts design §4.3). */
    public function hasExpiry(): bool
    {
        return $this !== self::Contract;
    }

    /**
     * What an employee may send: what they hold themselves. What the company
     * issues, HR adds; the personal photo has its own way (`ProfilePhotos`).
     *
     * @return list<self>
     */
    public static function fromEmployee(): array
    {
        return [
            self::IdFront,
            self::IdBack,
            self::Passport,
            self::GraduationCertificate,
            self::ExperienceCertificate,
            self::CourseCertificate,
            self::ShamCash,
            self::Cv,
            self::Other,
        ];
    }

    /**
     * What HR may put on the record: everything but the personal photo.
     *
     * @return list<self>
     */
    public static function fromHr(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $type): bool => $type !== self::PersonalPhoto));
    }

    /**
     * The types a document sent to an employee may be filed as.
     *
     * @return array<int, self>
     */
    public static function forSentDocuments(): array
    {
        return [
            self::Contract,
            self::Other,
            self::AppointmentDecision,
            self::PromotionDecision,
            self::WorkCertificate,
            self::Warning,
        ];
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }

    /**
     * For a form: which types there are and what each asks, so that a new one
     * reaches the clients without a release of theirs.
     *
     * @return array{value: int, label: string, needs_title: bool, one_copy: bool, has_expiry: bool}
     */
    public function describe(): array
    {
        return [...$this->toArray(), 'needs_title' => $this->needsTitle(), 'one_copy' => $this->hasOneCopy(), 'has_expiry' => $this->hasExpiry()];
    }

    /**
     * For HR's forms, which also need to know what they may add and which
     * permission reads it, so the dashboard keeps no list of its own.
     *
     * @return array{value: int, label: string, needs_title: bool, one_copy: bool, has_expiry: bool, hr_adds: bool, needs: ?string}
     */
    public function describeForHr(): array
    {
        return [
            ...$this->describe(),
            'hr_adds' => in_array($this, self::fromHr(), true),
            'needs'   => match (true) {
                $this->readsThroughSalary()   => EmployeeResource::VIEW_SALARY,
                $this->readsThroughIdentity() => EmployeeResource::VIEW_IDENTITY,
                default                       => null,
            },
        ];
    }

    public static function isDefined(int $value): bool
    {
        return self::tryFrom($value) instanceof self;
    }

    /**
     * @return array<int, array{value: int, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $case): array => $case->toArray(),
            self::cases(),
        );
    }
}
