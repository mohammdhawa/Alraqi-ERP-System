<?php

declare(strict_types=1);

namespace App\Modules\Departments\Enums;

/**
 * DepartmentLevel
 *
 * The tier of an organizational unit in the departments tree:
 *
 *   الإدارة العامة (GeneralAdministration, 1) -> إدارة (Division, 2) -> قسم (Section, 3) -> مكتب (Office, 4)
 *
 * An office may also sit directly under a division, skipping the section
 * (owner ruling 2026-12-08) — see parentTiers(). The levels themselves do not
 * move: an office is level 4 wherever it hangs.
 *
 * WHY a PHP enum and NOT a database column:
 * - `departments.level` stores the int and nothing else. This enum is a lens
 *   over that int, not a second copy of the fact. Two columns describing one
 *   fact (level + a `type`/`tier` string) drift apart the moment someone
 *   writes one without the other.
 * - Adding a tier is a ONE-LINE change here — no migration, no ALTER, no
 *   schema change, no downtime:
 *
 *       case Branch = 5;
 *
 *   That property is the entire reason `level` is an int rather than a SQL
 *   ENUM('division','section'). Preserve it. `Office` below was added exactly
 *   this way once the real company chart was examined: one case, one label arm,
 *   nothing else in the codebase touched.
 *
 * DEPTH IS FINAL AT FOUR. The company's own org chart, HR workbook, and new-hire
 * intake form all bottom out at مكتب, and the units below it (ورشة, machine
 * groupings) are job titles and asset categories rather than organizational
 * units — ratified decision #6, docs/phase-1.5-foundation-truth-up.md §2. A
 * fifth case is a business change, not a refactor.
 *
 * WHY it doubles as the registry of valid depth:
 * - A department's level MUST resolve to a case here. `tryFrom()` returning
 *   null is what validation uses to reject a row at an undefined depth, so
 *   the set of cases below IS the maximum depth of the tree. There is no
 *   separate max-depth constant to keep in sync.
 *
 * Keep per-tier rules in this enum. Scattering "what sits under a division"
 * across requests, services, and views is how hierarchy bugs start.
 */
enum DepartmentLevel: int
{
    case GeneralAdministration = 1;
    case Division              = 2;
    case Section               = 3;
    case Office                = 4;

    /**
     * Arabic display name for the tier.
     */
    public function label(): string
    {
        return match ($this) {
            self::GeneralAdministration => 'الإدارة العامة',
            self::Division              => 'إدارة',
            self::Section               => 'قسم',
            self::Office                => 'مكتب',
        };
    }

    /**
     * The tier directly BELOW this one in the ordering, or null if this is the
     * deepest defined tier. It is the DEFAULT child tier (what the seeders give
     * a child when the data does not say), not the rule of what may sit under
     * what — that is parentTiers() below.
     */
    public function next(): ?self
    {
        return self::tryFrom($this->value + 1);
    }

    /**
     * The tiers a unit at this tier may sit DIRECTLY under. Empty for the root
     * tier, which sits under nothing.
     *
     * The tree is ordered — a unit always sits under a shallower one — but it
     * is not strictly one-step. Owner ruling 2026-12-08: an office (مكتب) may
     * belong to a division directly, with no section between them (a technical
     * office under the technical division). Every other tier still sits exactly
     * one step below its parent: a section only under a division, a division
     * only under the general administration.
     *
     * This is the single definition of "what may sit under what". The guard,
     * childTiers() and holds() are all read from it.
     *
     * @return list<self>
     */
    public function parentTiers(): array
    {
        return match ($this) {
            self::Office => [self::Section, self::Division],
            default      => array_values(array_filter([$this->previous()])),
        };
    }

    /**
     * The tiers that may sit directly under this one, shallowest first. Empty
     * for the deepest tier: nothing may nest under مكتب.
     *
     * @return list<self>
     */
    public function childTiers(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $tier): bool => in_array($this, $tier->parentTiers(), true),
        ));
    }

    /**
     * Whether a unit at $child may sit directly under a unit at this tier.
     */
    public function holds(self $child): bool
    {
        return in_array($this, $child->parentTiers(), true);
    }

    /**
     * The tier directly ABOVE this one, or null if this tier is a root tier.
     */
    public function previous(): ?self
    {
        return self::tryFrom($this->value - 1);
    }

    /**
     * The tier a root row must be. The single root of the company tree is
     * always the general administration (الإدارة العامة); a division is never
     * a root.
     */
    public static function root(): self
    {
        return self::GeneralAdministration;
    }

    /**
     * Whether an arbitrary int maps to a defined tier. Used by validation to
     * reject undefined depths (e.g. level 5, one tier past مكتب).
     */
    public static function isDefined(int $level): bool
    {
        return self::tryFrom($level) instanceof self;
    }

    /**
     * All tiers, shallowest first — for select inputs and API metadata.
     *
     * @return array<int, array{value: int, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $level): array => [
                'value' => $level->value,
                'label' => $level->label(),
            ],
            self::cases(),
        );
    }
}
