<?php

declare(strict_types=1);

namespace App\Modules\Departments\Support;

use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Enums\Sector;
use App\Modules\Departments\Models\Department;

/**
 * DepartmentHierarchyGuard
 *
 * The SINGLE owner of the departments tree's structural invariants. Every rule
 * the schema cannot express lives here exactly once:
 *
 *   - defined-level      the level must map to a DepartmentLevel case.
 *   - root tier          a parentless unit must be الإدارة العامة (level 1).
 *   - singleton root     at most one row may be parentless. MySQL has no
 *                        partial index, so this is application-layer only.
 *   - child tier         a parented unit sits at a tier its parent's tier may
 *                        hold (DepartmentLevel::parentTiers): one step below,
 *                        or an office straight under a division. Nothing may
 *                        nest under the deepest defined tier.
 *   - no self-reference  a unit cannot be its own parent (update only).
 *   - no cycle           a unit cannot move under one of its own descendants
 *                        (update only).
 *   - children fit       a unit's new level must still hold every unit under
 *                        it (update only).
 *   - sector placement   الجهة may only be declared on an إدارة (level 2).
 *                        Everything else inherits it by walking up.
 *
 * WHY a standalone guard rather than logic in the form requests:
 * - Before this, the tier rules lived only in DepartmentRequest — the HTTP
 *   layer. Any non-HTTP writer (seeder, tinker, job, factory) bypassed them
 *   entirely, which is exactly how the seeder created four roots. The rules had
 *   to move to a layer every write path crosses.
 * - The logic must exist ONCE. Both entry points call this guard:
 *     * Form requests translate each violation into a 422 validator error,
 *       keeping the Arabic field-level UX.
 *     * The Department model's `saving` hook throws DepartmentHierarchyException
 *       on the first violation — the same standard the soft-delete children
 *       guard already set (a model hook that covers every path).
 *
 * Operates on primitives (level, parent_id, subject id) so it is coupled to
 * neither HTTP nor Eloquent events, and is trivially unit-testable.
 */
final class DepartmentHierarchyGuard
{
    /**
     * All invariants broken by a unit that would end up at $level under
     * $parentId carrying $sector. $subjectId is the row's own id on update, or
     * null on create (there is no row yet to self-reference, close a loop, or
     * exclude from the singleton-root count).
     *
     * $sector is the row's OWN stored value — never the inherited one. Callers
     * must read it raw (getRawOriginal / getAttributes), because
     * Department::sector() resolves up the tree and would hand this method a
     * value the row does not actually hold.
     *
     * @return list<HierarchyViolation>
     */
    public function violations(?int $level, ?int $parentId, ?int $subjectId, ?int $sector): array
    {
        // The level must resolve to a defined tier before any tier maths can
        // run. (The form request's Rule::enum catches this first over HTTP;
        // this branch is what protects the model-layer path.)
        if ($level === null || ! DepartmentLevel::isDefined($level)) {
            return [new HierarchyViolation('level', 'المستوى المحدد غير معرّف في هيكل الشركة.')];
        }

        if ($sector !== null && ($violation = $this->sectorViolation($level, $sector)) instanceof HierarchyViolation) {
            return [$violation];
        }

        // Root position: no parent.
        if ($parentId === null) {
            $violations = [];
            $root = DepartmentLevel::root();

            if ($level !== $root->value) {
                $violations[] = new HierarchyViolation('level', sprintf(
                    'الوحدة التنظيمية بدون وحدة أصل يجب أن تكون %s (المستوى %d).',
                    $root->label(),
                    $root->value,
                ));
            }

            // Singleton root: another parentless row already claims the trunk.
            if ($this->anotherRootExists($subjectId)) {
                $violations[] = new HierarchyViolation(
                    'parent_id',
                    'يوجد بالفعل وحدة جذر (الإدارة العامة) في هيكل الشركة، ولا يمكن إنشاء أكثر من جذر واحد.',
                );
            }

            return $violations;
        }

        // Rule 5: a unit cannot be its own parent (only possible on update).
        if ($subjectId !== null && $parentId === $subjectId) {
            return [new HierarchyViolation('parent_id', 'لا يمكن أن تكون الوحدة التنظيمية تابعة لنفسها.')];
        }

        // Rule 6 (no cycle): checked BEFORE loading the parent because it walks
        // raw parent_id pointers — no level cast — so it stays valid even if a
        // parent sits at a not-yet-defined tier, and it is the dominant error
        // when a move is both cyclic and mis-tiered.
        if ($subjectId !== null && $this->wouldCreateCycle($parentId, $subjectId)) {
            return [new HierarchyViolation(
                'parent_id',
                'لا يمكن نقل الوحدة التنظيمية لتصبح تابعة لإحدى الوحدات الفرعية التابعة لها.',
            )];
        }

        // find() respects the SoftDeletes scope, so a trashed parent reads as
        // missing — re-parenting a live unit under a deleted one is rejected.
        $parent = Department::find($parentId);

        if (! $parent instanceof Department) {
            return [new HierarchyViolation('parent_id', 'الوحدة التنظيمية الأصل غير موجودة أو تم حذفها.')];
        }

        // Rule 2 (child tier): the parent's tier must be one the unit's tier may
        // sit under (DepartmentLevel::parentTiers) — one step down, except that
        // an office may also hang straight off a division. Nothing may nest
        // under the deepest defined tier.
        $allowed = $parent->level->childTiers();

        if ($allowed === []) {
            return [new HierarchyViolation('parent_id', sprintf(
                'لا يمكن إضافة وحدات فرعية تحت %s لأنها أدنى مستوى في هيكل الشركة.',
                $parent->level->label(),
            ))];
        }

        if (! $parent->level->holds(DepartmentLevel::from($level))) {
            return [new HierarchyViolation('level', sprintf(
                'الوحدة التابعة لـ%s يجب أن تكون %s.',
                $parent->level->label(),
                $this->tierList($allowed),
            ))];
        }

        // Rule 7 (children keep fitting): changing a unit's own level must not
        // strand the units under it. Before an office could sit under a
        // division this could not happen through a valid write — a section's
        // level was pinned by its parent — but now a section under a division
        // may become an office, and its offices would end up under an office.
        if ($subjectId !== null && ($violation = $this->childrenViolation($level, $subjectId)) instanceof HierarchyViolation) {
            return [$violation];
        }

        return [];
    }

    /**
     * Why the units under $subjectId would not fit under it at $level, or null
     * if they all would. Trashed children are ignored: they are not in the tree.
     */
    private function childrenViolation(int $level, int $subjectId): ?HierarchyViolation
    {
        $tier = DepartmentLevel::from($level);

        $misfit = Department::query()
            ->where('parent_id', $subjectId)
            ->whereNotIn('level', array_map(fn (DepartmentLevel $t): int => $t->value, $tier->childTiers()))
            ->value('level');

        if ($misfit === null) {
            return null;
        }

        // value() goes through the model's enum cast.
        $misfit = $misfit instanceof DepartmentLevel ? $misfit : DepartmentLevel::from((int) $misfit);

        return new HierarchyViolation('level', sprintf(
            'لا يمكن تغيير مستوى الوحدة إلى %s لأن تحتها وحدات من مستوى %s، ولا تتبع هذه الوحداتُ %s.',
            $tier->label(),
            $misfit->label(),
            $tier->label(),
        ));
    }

    /**
     * «قسم (المستوى 3)» or «قسم (المستوى 3) أو مكتب (المستوى 4)».
     *
     * @param  list<DepartmentLevel>  $tiers
     */
    private function tierList(array $tiers): string
    {
        return implode(' أو ', array_map(
            fn (DepartmentLevel $tier): string => sprintf('%s (المستوى %d)', $tier->label(), $tier->value),
            $tiers,
        ));
    }

    /**
     * Why a stored sector may not be written on this row, or null if it may.
     *
     * The placement rule is what keeps الجهة a single fact. Sections and offices
     * read their sector by walking up to the nearest ancestor holding one, so a
     * value stored on them is a COPY — and a copy survives the row being
     * re-parented into the other sector, at which point it does not merely go
     * stale: because the walk halts at the first non-null ancestor, the stale
     * copy shadows the truth from the entire subtree beneath it.
     *
     * This is not a hypothetical. DepartmentResource exposes the RESOLVED
     * sector so clients need not rebuild the tree to display it, which means a
     * section reads back as `"sector": 1`. Any client that edits one field and
     * PUTs the whole object back — the default behaviour of essentially every
     * generated HTTP client — posts that 1 onto the section's own row. Nobody
     * did anything wrong; a read-modify-write round trip is all it takes. So
     * the refusal lives here, in the layer the seeder, tinker, jobs and the
     * HTTP front door all cross, rather than in a form request the other three
     * write around.
     */
    private function sectorViolation(int $level, int $sector): ?HierarchyViolation
    {
        if (! Sector::isDefined($sector)) {
            return new HierarchyViolation('sector', 'الجهة المحددة غير معرّفة في هيكل الشركة.');
        }

        $declaredAt = Sector::declaredAt();

        if ($level !== $declaredAt->value) {
            return new HierarchyViolation('sector', sprintf(
                'الجهة تُحدَّد على مستوى %s (المستوى %d) فقط؛ الوحدات الأدنى ترث جهتها من الوحدة الأعلى.',
                $declaredAt->label(),
                $declaredAt->value,
            ));
        }

        return null;
    }

    /**
     * Whether a parentless department other than $subjectId already exists.
     * Uses the default (non-trashed) scope: a soft-deleted row does not hold
     * the root slot — though the root is undeletable, so this is belt-and-braces.
     */
    private function anotherRootExists(?int $subjectId): bool
    {
        return Department::query()
            ->whereNull('parent_id')
            ->when($subjectId !== null, fn ($query) => $query->whereKeyNot($subjectId))
            ->exists();
    }

    /**
     * Whether making $parentId the parent of $subjectId would close a loop.
     *
     * Walks UP from the candidate parent: if $subjectId appears among its
     * ancestors, the candidate sits below the subject — the exact condition we
     * reject. O(depth), which DepartmentLevel bounds. The visited set stops the
     * walk from hanging if a cycle ever reached the data by some other path.
     */
    private function wouldCreateCycle(int $parentId, int $subjectId): bool
    {
        $visited = [];
        $ancestorId = $parentId;

        while ($ancestorId !== null && ! isset($visited[$ancestorId])) {
            if ($ancestorId === $subjectId) {
                return true;
            }

            $visited[$ancestorId] = true;
            $parentValue = Department::whereKey($ancestorId)->value('parent_id');
            $ancestorId = $parentValue === null ? null : (int) $parentValue;
        }

        return false;
    }
}
