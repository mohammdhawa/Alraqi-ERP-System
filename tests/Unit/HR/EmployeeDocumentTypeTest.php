<?php

declare(strict_types=1);

namespace Tests\Unit\HR;

use App\Modules\HR\Enums\EmployeeDocumentType;
use Tests\TestCase;

class EmployeeDocumentTypeTest extends TestCase
{
    public function test_the_new_types_and_their_labels(): void
    {
        $this->assertSame(9, EmployeeDocumentType::AppointmentDecision->value);
        $this->assertSame(10, EmployeeDocumentType::PromotionDecision->value);
        $this->assertSame(11, EmployeeDocumentType::WorkCertificate->value);
        $this->assertSame(12, EmployeeDocumentType::Warning->value);

        $this->assertSame('قرار تعيين', EmployeeDocumentType::AppointmentDecision->label());
        $this->assertSame('قرار ترقية', EmployeeDocumentType::PromotionDecision->label());
        $this->assertSame('شهادة عمل', EmployeeDocumentType::WorkCertificate->label());
        $this->assertSame('إنذار', EmployeeDocumentType::Warning->label());

        $this->assertSame(['جواز السفر', 'شهادة خبرة', 'شهادة دورة'], array_map(
            static fn (int $value): string => EmployeeDocumentType::from($value)->label(),
            [13, 14, 15],
        ));

        $this->assertCount(15, EmployeeDocumentType::options());
        $this->assertTrue(EmployeeDocumentType::isDefined(15));
        $this->assertFalse(EmployeeDocumentType::isDefined(16));
    }

    /** What each type is (employee file design §4). */
    public function test_what_each_type_is(): void
    {
        $values = static fn (array $types): array => array_map(static fn (EmployeeDocumentType $type): int => $type->value, $types);
        $where = static fn (string $is): array => $values(array_values(array_filter(
            EmployeeDocumentType::cases(),
            static fn (EmployeeDocumentType $type): bool => $type->{$is}(),
        )));

        $this->assertSame([1, 2, 13], $where('readsThroughIdentity'));
        $this->assertSame([1, 2, 4, 5, 6, 13], $where('hasOneCopy'));
        $this->assertSame([3, 8, 14, 15], $where('needsTitle'));
        $this->assertEqualsCanonicalizing([1, 2, 3, 4, 6, 8, 13, 14, 15], $values(EmployeeDocumentType::fromEmployee()));
        $this->assertNotContains(5, $values(EmployeeDocumentType::fromHr()));
        $this->assertCount(14, EmployeeDocumentType::fromHr());
        // When a contract ends is said by the contract, not by its scan (contracts design §4.3).
        $this->assertSame(array_values(array_diff(range(1, 15), [7])), $where('hasExpiry'));
    }

    public function test_the_salary_types(): void
    {
        $salary = array_values(array_filter(
            EmployeeDocumentType::cases(),
            static fn (EmployeeDocumentType $type): bool => $type->readsThroughSalary(),
        ));

        $this->assertEqualsCanonicalizing([4, 7, 9, 10], array_map(static fn ($type) => $type->value, $salary));
        $this->assertTrue(EmployeeDocumentType::ShamCash->isPaymentInstrument());
        $this->assertFalse(EmployeeDocumentType::Contract->isPaymentInstrument());
    }

    public function test_the_types_a_sent_document_may_be_filed_as(): void
    {
        $this->assertSame(
            [7, 8, 9, 10, 11, 12],
            array_map(static fn (EmployeeDocumentType $type): int => $type->value, EmployeeDocumentType::forSentDocuments()),
        );
    }
}
