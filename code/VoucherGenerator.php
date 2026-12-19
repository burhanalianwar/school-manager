<?php

namespace App\Services\Fees;

use App\Models\AcademicSession;
use App\Models\Discount;
use App\Models\Family;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\Student;
use App\Models\Voucher;
use App\Support\Sequence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Creates the month's charges for a family and issues the voucher(s): one per family (siblings
 * combined) or one per student. Earlier unpaid dues are carried forward as arrears and the
 * older voucher is marked "superseded". Generating the same month twice does nothing.
 */
class VoucherGenerator
{
    public function __construct(protected FeeCalculator $calc, protected FeeLedger $ledger) {}

    /**
     * @param  array{due_date?: string, issue_date?: string, mode?: string, student_ids?: list<int>|null, regenerate?: bool, session?: AcademicSession|null, months_count?: int, task_id?: int|null}  $opts
     * @return list<Voucher>
     */
    public function generateForFamily(Family $family, Carbon $month, array $opts = []): array
    {
        $month = $month->copy()->startOfMonth();
        $session = $opts['session'] ?? AcademicSession::current();
        if (! $session) {
            return [];
        }
        $mode = $opts['mode'] ?? (string) setting('fees.voucher_mode', 'family');
        $dueDate = Carbon::parse($opts['due_date'] ?? $month->copy()->day(min(28, (int) setting('fees.due_day', 10)))->toDateString());
        $issueDate = Carbon::parse($opts['issue_date'] ?? now()->toDateString());

        return DB::transaction(function () use ($family, $month, $session, $mode, $dueDate, $issueDate, $opts) {
            Family::query()->whereKey($family->id)->lockForUpdate()->first(['id']);

            $existing = Voucher::query()->where('family_id', $family->id)->where('month', $month->toDateString())->where('status', '!=', 'cancelled')->get();
            if ($existing->isNotEmpty()) {
                if (empty($opts['regenerate'])) {
                    return [];
                }
                foreach ($existing as $old) {
                    $this->cancel($old, 'Regenerated');
                }
            }

            // Everyone in the family who studies here this month, eldest first (sibling order).
            $siblings = Student::query()->where('family_id', $family->id)
                ->where(fn ($q) => $q->where('status', 'active')->orWhere('left_on', '>=', $month->toDateString()))
                ->orderByRaw('dob IS NULL')->orderBy('dob')->orderBy('id')->get();
            $ranks = [];
            foreach ($siblings->where('status', 'active')->values() as $i => $s) {
                $ranks[$s->id] = $i + 1;
            }
            $students = isset($opts['student_ids'])
                ? $siblings->whereIn('id', $opts['student_ids'])->values()
                : $siblings;
            if ($students->isEmpty()) {
                return [];
            }

            $heads = FeeHead::active();
            $discounts = Discount::query()->whereIn('student_id', $students->pluck('id'))->where('is_active', true)->get()->groupBy('student_id');
            $priorCharges = FeeCharge::query()->whereIn('student_id', $students->pluck('id'))->live()->whereNotNull('fee_head_id')
                ->get(['student_id', 'fee_head_id', 'month']);
            $oneTimeHeadIds = $heads->where('frequency', 'one_time')->pluck('id')->all();

            // 1. Fines for earlier vouchers that went past their due date unpaid.
            $this->applyOverdueFines($family, $issueDate);

            // 2. This month's charges (or several months for a quarterly / multi-month voucher).
            $newCharges = [];
            $monthsCount = max(1, min(12, (int) ($opts['months_count'] ?? 1)));
            foreach ($students as $student) {
                $prior = $priorCharges->where('student_id', $student->id);
                $oneTime = $prior->whereIn('fee_head_id', $oneTimeHeadIds)->pluck('fee_head_id')->unique()->values()->all();
                $billed = $prior->map(fn ($c) => $c->fee_head_id.'|'.Carbon::parse($c->month)->toDateString())->all();
                $lines = [];
                for ($i = 0; $i < $monthsCount; $i++) {
                    $m = $month->copy()->addMonths($i);
                    if ($m->gt(Carbon::parse($session->ends_on))) {
                        break;
                    }
                    foreach ($this->calc->linesForStudent($student, $m, $session, $heads, $discounts->get($student->id, collect()), $ranks[$student->id] ?? 1, $oneTime, $billed) as $line) {
                        $lines[] = $line;
                        $billed[] = $line['fee_head_id'].'|'.$line['month'];
                        if (in_array($line['fee_head_id'], $oneTimeHeadIds, true)) {
                            $oneTime[] = $line['fee_head_id'];
                        }
                    }
                }
                foreach ($lines as $line) {
                    $newCharges[] = FeeCharge::query()->create($line + [
                        'family_id' => $family->id,
                        'student_id' => $student->id,
                        'session_id' => $session->id,
                        'type' => 'fee',
                        'paid' => 0,
                        'balance' => $line['amount'],
                        'due_date' => $dueDate->toDateString(),
                        'created_by' => auth()->id(),
                    ]);
                }
            }
            if ($newCharges === []) {
                return [];
            }

            // 3. Advance credit is applied to the new charges.
            $this->ledger->reallocate($family->id);

            // 4. Issue voucher(s).
            $groups = $mode === 'student'
                ? $students->mapWithKeys(fn ($s) => [$s->id => [$s->id]])->all()
                : [0 => $students->pluck('id')->all()];

            $vouchers = [];
            foreach ($groups as $studentId => $ids) {
                $voucher = $this->issue($family, $month, $session, $dueDate, $issueDate, $mode === 'student' ? (int) $studentId : null, $ids, collect($newCharges)->pluck('id')->all(), $opts['task_id'] ?? null);
                if ($voucher) {
                    $vouchers[] = $voucher;
                }
            }

            return $vouchers;
        });
    }

    /**
     * @param  list<int>  $studentIds
     * @param  list<int>  $newChargeIds
     */
    protected function issue(Family $family, Carbon $month, AcademicSession $session, Carbon $dueDate, Carbon $issueDate, ?int $studentId, array $studentIds, array $newChargeIds, ?int $taskId): ?Voucher
    {
        $q = FeeCharge::query()->where('family_id', $family->id)->live();
        if ($studentId !== null) {
            // Per-student vouchers: the student's own dues; family-level charges go on the eldest child's voucher.
            $eldest = Student::query()->where('family_id', $family->id)->where('status', 'active')->orderByRaw('dob IS NULL')->orderBy('dob')->orderBy('id')->value('id');
            $q->where(fn ($w) => $w->whereIn('student_id', $studentIds)->when($eldest === $studentId, fn ($e) => $e->orWhereNull('student_id')));
        }
        $all = $q->get();

        $current = $all->whereIn('id', $newChargeIds);
        if ($current->isEmpty() && $studentId !== null) {
            return null;
        }
        $arrears = $all->whereNotIn('id', $newChargeIds)->where('balance', '>', 0);

        $currentNet = (int) $current->sum('amount');
        $currentDue = (int) $current->sum('balance');
        $arrearsDue = (int) $arrears->sum('balance');
        if ($currentNet === 0 && $arrearsDue === 0) {
            return null; // e.g. free-seat student with nothing owed
        }

        $voucher = Voucher::query()->create([
            'number' => Sequence::voucherNumber($month),
            'family_id' => $family->id,
            'student_id' => $studentId,
            'session_id' => $session->id,
            'campus_id' => CampusScope::campusFor($family, $studentId),
            'month' => $month->toDateString(),
            'months' => $current->pluck('month')->map(fn ($m) => Carbon::parse($m)->toDateString())->unique()->sort()->values()->all(),
            'issue_date' => $issueDate->toDateString(),
            'due_date' => $dueDate->toDateString(),
            'current_amount' => $currentNet,
            'arrears' => $arrearsDue,
            'credit_applied' => $currentNet - $currentDue,
            'total' => $currentDue + $arrearsDue,
            'fine_after_due' => $this->calc->projectedFine($currentNet, $dueDate),
            'arrears_breakdown' => $arrears->groupBy(fn ($c) => Carbon::parse($c->month)->format('Y-m'))
                ->map(fn ($g, $m) => ['month' => $m.'-01', 'amount' => (int) $g->sum('balance')])->values()->all(),
            'status' => $currentDue + $arrearsDue > 0 ? 'unpaid' : 'paid',
            'task_id' => $taskId,
            'generated_by' => auth()->id(),
        ]);

        FeeCharge::query()->whereIn('id', $current->pluck('id'))->whereNull('voucher_id')->update(['voucher_id' => $voucher->id]);
        $pivot = [];
        foreach ($current as $c) {
            $pivot[] = ['voucher_id' => $voucher->id, 'fee_charge_id' => $c->id, 'is_arrear' => false];
        }
        foreach ($arrears as $c) {
            $pivot[] = ['voucher_id' => $voucher->id, 'fee_charge_id' => $c->id, 'is_arrear' => true];
        }
        DB::table('voucher_charge')->insert($pivot);

        // Older open vouchers are now covered by this one.
        $older = Voucher::query()->where('family_id', $family->id)->whereKeyNot($voucher->id)->whereIn('status', Voucher::OPEN)
            ->where('month', '<', $month->toDateString());
        if ($studentId !== null) {
            $older->where('student_id', $studentId);
        }
        $older->update(['status' => 'superseded']);

        return $voucher;
    }

    /**
     * Add the late fine (once) to every open voucher of the family whose due date has passed.
     */
    public function applyOverdueFines(Family $family, Carbon $asOf): void
    {
        $overdue = Voucher::query()->where('family_id', $family->id)->whereIn('status', Voucher::OPEN)
            ->where('due_date', '<', $asOf->toDateString())->get();
        foreach ($overdue as $v) {
            $this->applyFine($v, $asOf);
        }
    }

    /**
     * Create the fine charge for a voucher paid (or still unpaid) after its due date. Returns the fine amount.
     */
    public function applyFine(Voucher $voucher, Carbon $paidOn): int
    {
        if (FeeCharge::query()->where('type', 'fine')->where('voucher_id', $voucher->id)->exists()) {
            return 0;
        }
        $unpaidCurrent = (int) FeeCharge::query()->where('voucher_id', $voucher->id)->where('type', 'fee')->live()->sum('balance');
        if ($unpaidCurrent <= 0) {
            return 0;
        }
        $fine = $this->calc->fine((int) $voucher->current_amount, $voucher->due_date, $paidOn);
        if ($fine <= 0) {
            return 0;
        }
        $charge = FeeCharge::query()->create([
            'family_id' => $voucher->family_id,
            'student_id' => $voucher->student_id,
            'voucher_id' => $voucher->id,
            'session_id' => $voucher->session_id,
            'type' => 'fine',
            'month' => $voucher->month->toDateString(),
            'description' => 'Late payment fine ('.$voucher->month->format('M Y').')',
            'gross' => $fine,
            'discount' => 0,
            'amount' => $fine,
            'paid' => 0,
            'balance' => $fine,
            'due_date' => $voucher->due_date->toDateString(),
            'created_by' => auth()->id(),
        ]);
        DB::table('voucher_charge')->insertOrIgnore(['voucher_id' => $voucher->id, 'fee_charge_id' => $charge->id, 'is_arrear' => false]);

        return $fine;
    }

    /**
     * Cancel a voucher: its unpaid charges are removed; anything already paid stays on the account.
     */
    public function cancel(Voucher $voucher, string $reason): void
    {
        DB::transaction(function () use ($voucher, $reason) {
            $charges = FeeCharge::query()->where('voucher_id', $voucher->id)->get();
            foreach ($charges as $c) {
                if ((int) $c->paid === 0) {
                    DB::table('voucher_charge')->where('fee_charge_id', $c->id)->delete();
                    $c->delete();
                }
            }
            $voucher->update(['status' => 'cancelled', 'cancel_reason' => $reason]);
            // A superseded predecessor becomes the payable voucher again.
            Voucher::query()->where('family_id', $voucher->family_id)->where('status', 'superseded')
                ->where('month', '<', $voucher->month->toDateString())
                ->when($voucher->student_id, fn ($q) => $q->where('student_id', $voucher->student_id))
                ->orderByDesc('month')->limit(1)->update(['status' => 'unpaid']);
            $this->ledger->reallocate($voucher->family_id);
        });
    }

    /**
     * Families to bill for a scope (whole school, class, section, family or one student).
     *
     * @param  array{class_id?: int|string|null, section_id?: int|string|null, family_id?: int|string|null, student_id?: int|string|null, campus_id?: int|string|null}  $scope
     * @return Collection<int, int>
     */
    public static function familyIdsForScope(array $scope): Collection
    {
        return Student::query()->where('status', 'active')
            // A campus of 0 (staff without a campus) bills nobody — never the whole school.
            ->when(isset($scope['campus_id']) && $scope['campus_id'] !== '', fn ($q) => $q->where('campus_id', (int) $scope['campus_id']))
            ->when(! empty($scope['class_id']), fn ($q) => $q->where('class_id', $scope['class_id']))
            ->when(! empty($scope['section_id']), fn ($q) => $q->where('section_id', $scope['section_id']))
            ->when(! empty($scope['family_id']), fn ($q) => $q->where('family_id', $scope['family_id']))
            ->when(! empty($scope['student_id']), fn ($q) => $q->whereKey($scope['student_id']))
            ->distinct()->orderBy('family_id')->pluck('family_id');
    }
}
