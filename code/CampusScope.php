<?php

namespace App\Services\Fees;

use App\Models\Campus;
use App\Models\Family;
use App\Models\Payment;
use App\Models\Student;
use App\Models\Voucher;
use App\Support\CampusContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Campus filters for money records (fees, payments, expenses, reports).
 *
 * A family belongs to a campus when its own campus is that campus, or — for families whose campus
 * was never recorded — when one of its children studies there. Vouchers and payments carry the
 * campus they were issued in; older rows without one fall back to their family's campus.
 *
 * Every method takes the campus explicitly (null = all campuses, no filter); callers normally pass
 * CampusContext::id().
 */
class CampusScope
{
    /**
     * Limit a families query (or a query joined to families) to a campus.
     *
     * @template T of Builder|QueryBuilder
     *
     * @param  T  $q
     * @return T
     */
    public static function families(Builder|QueryBuilder $q, ?int $campusId, string $table = 'families'): Builder|QueryBuilder
    {
        if ($campusId === null) {
            $allowed = static::restrictedIds();

            return $allowed === null ? $q : $q->whereIn($table.'.id', static::familyIdsIn($allowed));
        }

        return $q->where(fn ($w) => $w->where($table.'.campus_id', $campusId)
            ->orWhere(fn ($n) => $n->whereNull($table.'.campus_id')->whereExists(fn ($s) => $s->selectRaw('1')->from('students')
                ->whereColumn('students.family_id', $table.'.id')->where('students.campus_id', $campusId))));
    }

    /**
     * Sub-query of the ids of the families in a campus.
     */
    public static function familyIds(int $campusId): QueryBuilder
    {
        return static::families(DB::table('families')->select('families.id'), $campusId);
    }

    /**
     * Limit rows that point at a family (fee charges, refunds, plans…) to a campus.
     *
     * @template T of Builder|QueryBuilder
     *
     * @param  T  $q
     * @return T
     */
    public static function byFamily(Builder|QueryBuilder $q, ?int $campusId, string $column = 'family_id'): Builder|QueryBuilder
    {
        if ($campusId === null) {
            $allowed = static::restrictedIds();

            return $allowed === null ? $q : $q->whereIn($column, static::familyIdsIn($allowed));
        }

        return $q->whereIn($column, static::familyIds($campusId));
    }

    /**
     * Limit vouchers or payments (rows with their own campus_id and a family_id) to a campus.
     *
     * @template T of Builder|QueryBuilder
     *
     * @param  T  $q
     * @return T
     */
    public static function records(Builder|QueryBuilder $q, ?int $campusId, string $table): Builder|QueryBuilder
    {
        if ($campusId === null) {
            $allowed = static::restrictedIds();
            if ($allowed === null) {
                return $q;
            }

            return $allowed === [] ? $q->whereRaw('1 = 0') : $q->where(fn ($w) => $w->whereIn($table.'.campus_id', $allowed)
                ->orWhere(fn ($n) => $n->whereNull($table.'.campus_id')->whereIn($table.'.family_id', static::familyIdsIn($allowed))));
        }

        return $q->where(fn ($w) => $w->where($table.'.campus_id', $campusId)
            ->orWhere(fn ($n) => $n->whereNull($table.'.campus_id')->whereIn($table.'.family_id', static::familyIds($campusId))));
    }

    /**
     * Campuses a restricted signed-in user may see when no single campus is given; null = no limit.
     *
     * @return list<int>|null
     */
    protected static function restrictedIds(): ?array
    {
        return CampusContext::restricts() ? (CampusContext::visibleIds() ?? []) : null;
    }

    /**
     * Sub-query of the ids of the families in any of these campuses (an empty list matches none).
     *
     * @param  list<int>  $campusIds
     */
    public static function familyIdsIn(array $campusIds): QueryBuilder
    {
        $q = DB::table('families')->select('families.id');
        if ($campusIds === []) {
            return $q->whereRaw('1 = 0');
        }

        return $q->where(fn ($w) => $w->whereIn('families.campus_id', $campusIds)
            ->orWhere(fn ($n) => $n->whereNull('families.campus_id')->whereExists(fn ($s) => $s->selectRaw('1')->from('students')
                ->whereColumn('students.family_id', 'families.id')->whereIn('students.campus_id', $campusIds))));
    }

    /**
     * Is this family part of the campus being worked in (always true for "All campuses")? Staff
     * without a campus (or whose campus was deactivated) have no family in context.
     */
    public static function familyInContext(Family|int $family): bool
    {
        return static::familyInCampuses($family, CampusContext::visibleIds());
    }

    /**
     * May the signed-in user open this family's records at all (family page, ledger, vouchers,
     * receipts)? Unlike familyInContext() this ignores the campus an owner picked in the top bar.
     */
    public static function familyAllowed(Family|int $family): bool
    {
        return ! CampusContext::restricts() || static::familyInCampuses($family, CampusContext::visibleIds() ?? []);
    }

    /**
     * May the signed-in user open this voucher or payment? Its own campus decides; older rows without
     * one fall back to the family's campus (same rule as records()).
     */
    public static function recordAllowed(Voucher|Payment $record): bool
    {
        if (! CampusContext::restricts()) {
            return true;
        }
        if ($record->campus_id !== null) {
            return CampusContext::allows((int) $record->campus_id);
        }

        return static::familyInCampuses((int) $record->family_id, CampusContext::visibleIds() ?? []);
    }

    /**
     * @param  list<int>|null  $campusIds  null = no limit
     */
    protected static function familyInCampuses(Family|int $family, ?array $campusIds): bool
    {
        if ($campusIds === null) {
            return true;
        }
        $id = $family instanceof Family ? $family->id : $family;

        return static::familyIdsIn($campusIds)->where('families.id', $id)->exists();
    }

    /**
     * Stop with 403 when the family belongs to another campus than the one being worked in.
     */
    public static function authorizeFamily(Family|int $family): void
    {
        abort_unless(static::familyInContext($family), 403, __('This family belongs to another campus.'));
    }

    /**
     * Campus to stamp on a new voucher or payment: the student's campus for a per-student voucher,
     * otherwise the family's campus, otherwise where the eldest child studies.
     */
    public static function campusFor(Family $family, ?int $studentId = null): ?int
    {
        if ($studentId !== null && ($id = Student::query()->whereKey($studentId)->value('campus_id'))) {
            return (int) $id;
        }
        if ($family->campus_id) {
            return (int) $family->campus_id;
        }
        $id = Student::withTrashed()->where('family_id', $family->id)->whereNotNull('campus_id')
            ->orderByRaw("status = 'active' DESC")->orderByRaw('dob IS NULL')->orderBy('dob')->orderBy('id')->value('campus_id');

        return $id ? (int) $id : null;
    }

    /**
     * Campuses to show a per-campus breakdown for: all active campuses when "All campuses" is
     * chosen in a multi-campus school, otherwise none.
     *
     * @return array<int, string> id => name
     */
    public static function breakdownCampuses(): array
    {
        if (! Campus::isMulti() || CampusContext::id() !== null) {
            return [];
        }

        return Campus::active()->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
    }

    /**
     * "Fee collection – City Campus" when a campus is chosen; "… – All campuses" in a multi-campus
     * school; unchanged for a one-campus school.
     */
    public static function title(string $title): string
    {
        return Campus::isMulti() ? $title.' – '.CampusContext::label() : $title;
    }

    /**
     * File name for an export: "fee-collection-city-campus" (unchanged for a one-campus school).
     */
    public static function fileName(string $name): string
    {
        $campus = CampusContext::current();

        return $campus ? $name.'-'.(Str::slug($campus->name) ?: 'campus-'.$campus->id) : $name;
    }
}
