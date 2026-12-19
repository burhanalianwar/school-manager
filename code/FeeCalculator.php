<?php

namespace App\Services\Fees;

use App\Models\AcademicSession;
use App\Models\Discount;
use App\Models\FeeHead;
use App\Models\FeeStructure;
use App\Models\Student;
use App\Models\TransportRoute;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Every fee amount in the system is computed here: which heads are billed in a month, discounts,
 * the automatic sibling discount, free seats, vacation-month rules and late fines.
 * All amounts are whole rupees (integers); percentages are rounded half-up once.
 */
class FeeCalculator
{
    /**
     * Charge lines for one student for a billing month.
     *
     * @param  Collection<int, FeeHead>  $heads
     * @param  Collection<int, Discount>  $discounts  the student's discounts
     * @param  list<int>  $billedOneTime  one-time head ids already billed to this student
     * @param  list<string>  $alreadyBilled  "headId|Y-m-d" keys already billed to this student
     * @return list<array{fee_head_id: int, month: string, description: string, gross: int, discount: int, amount: int, discount_details: list<array<string, mixed>>}>
     */
    public function linesForStudent(
        Student $student,
        CarbonInterface $month,
        AcademicSession $session,
        Collection $heads,
        Collection $discounts,
        int $siblingRank = 1,
        array $billedOneTime = [],
        array $alreadyBilled = [],
    ): array {
        $month = Carbon::parse($month)->startOfMonth();

        if ($student->left_on && Carbon::parse($student->left_on)->startOfMonth()->lt($month)) {
            return [];
        }
        $admittedMonth = Carbon::parse($student->admission_date)->startOfMonth();
        if ($admittedMonth->gt($month)) {
            return [];
        }

        // Months whose monthly fee goes on this voucher: this month (unless waived/advance-billed)
        // plus following "advance" vacation months.
        $monthlyMonths = [];
        $mode = $session->vacationMode((int) $month->month);
        if ($mode === 'charge') {
            $monthlyMonths[] = $month->copy();
        }
        if ($mode !== 'advance') {
            $next = $month->copy()->addMonth();
            while ($next->lte(Carbon::parse($session->ends_on)) && $session->vacationMode((int) $next->month) === 'advance') {
                $monthlyMonths[] = $next->copy();
                $next->addMonth();
            }
        }

        $lines = [];
        $newThisSession = Carbon::parse($student->admission_date)->gte(Carbon::parse($session->starts_on));

        foreach ($heads as $head) {
            $amount = FeeStructure::amountFor($session->id, $student->campus_id, $student->class_id, $head->id);
            if ($head->code === 'TRANSPORT' && module_enabled('transport')) {
                // Transport is billed only to students on a route, at that route's fee.
                $amount = $student->transport_route_id ? $this->routeFee((int) $student->transport_route_id) : null;
            }
            if (! $amount) {
                continue;
            }

            $billMonths = match ($head->frequency) {
                'monthly' => $monthlyMonths,
                'one_time' => $newThisSession && ! in_array($head->id, $billedOneTime, true) ? [$month->copy()] : [],
                default => $head->billedInMonth((int) $month->month) ? [$month->copy()] : [],
            };

            foreach ($billMonths as $billMonth) {
                if (in_array($head->id.'|'.$billMonth->toDateString(), $alreadyBilled, true)) {
                    continue;
                }
                [$discount, $details] = $this->discount($amount, $head, $billMonth, $discounts, $siblingRank);
                $label = $head->name;
                if ($head->frequency === 'monthly' && ! $billMonth->equalTo($month)) {
                    $label .= ' ('.$billMonth->format('M Y').')';
                }
                $lines[] = [
                    'fee_head_id' => $head->id,
                    'month' => $billMonth->toDateString(),
                    'description' => $label,
                    'gross' => $amount,
                    'discount' => $discount,
                    'amount' => $amount - $discount,
                    'discount_details' => $details,
                ];
            }
        }

        return $lines;
    }

    /**
     * Discount on one charge. Free seat = 100%. Otherwise the best single discount applies
     * (or they add up, if the school chose "add" in fee settings), never more than the charge.
     *
     * @param  Collection<int, Discount>  $discounts
     * @return array{0: int, 1: list<array<string, mixed>>}
     */
    public function discount(int $gross, FeeHead $head, CarbonInterface $month, Collection $discounts, int $siblingRank = 1): array
    {
        $candidates = [];

        foreach ($discounts as $d) {
            if (! $d->appliesTo($month, $head->id)) {
                continue;
            }
            if ($d->type === 'free_seat') {
                return [$gross, [['type' => 'free_seat', 'mode' => 'percent', 'value' => 100, 'amount' => $gross, 'discount_id' => $d->id]]];
            }
            $amt = $d->mode === 'percent' ? $this->percentOf($gross, (int) $d->value) : min($gross, (int) $d->value);
            $candidates[] = ['type' => $d->type, 'mode' => $d->mode, 'value' => (int) $d->value, 'amount' => $amt, 'discount_id' => $d->id];
        }

        if (setting('fees.sibling_enabled') && $siblingRank >= 2 && $this->siblingHead($head)) {
            $pct = (int) ($siblingRank === 2 ? setting('fees.sibling_2nd_percent', 0) : setting('fees.sibling_3rd_percent', 0));
            if ($pct > 0) {
                $candidates[] = ['type' => 'sibling', 'mode' => 'percent', 'value' => $pct, 'amount' => $this->percentOf($gross, $pct), 'rank' => $siblingRank];
            }
        }

        if ($candidates === []) {
            return [0, []];
        }

        if (setting('fees.discount_stacking', 'best') === 'add') {
            $total = min($gross, array_sum(array_column($candidates, 'amount')));

            return [$total, $candidates];
        }

        usort($candidates, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        return [min($gross, $candidates[0]['amount']), [$candidates[0]]];
    }

    /** @var array<int, int>|null */
    protected ?array $routeFees = null;

    protected function routeFee(int $routeId): ?int
    {
        $this->routeFees ??= TransportRoute::query()->where('is_active', true)->pluck('fee', 'id')->map(fn ($f) => (int) $f)->all();

        return $this->routeFees[$routeId] ?? null;
    }

    protected function siblingHead(FeeHead $head): bool
    {
        return $head->sibling_discount || in_array($head->code, (array) setting('fees.sibling_head_codes', ['TUITION']), true);
    }

    public function percentOf(int $amount, int|float $percent): int
    {
        return (int) round($amount * $percent / 100, 0, PHP_ROUND_HALF_UP);
    }

    /**
     * Late payment fine on a voucher's amount when paid on $paidOn (null = today).
     */
    public function fine(int $base, CarbonInterface $dueDate, ?CarbonInterface $paidOn = null): int
    {
        $paidOn = Carbon::parse($paidOn ?? now())->startOfDay();
        $due = Carbon::parse($dueDate)->startOfDay();
        $grace = (int) setting('fees.fine_after_days', 0);
        $daysLate = (int) $due->diffInDays($paidOn, false);

        if ($base <= 0 || $daysLate <= $grace) {
            return 0;
        }

        $amount = (int) setting('fees.fine_amount', 0);
        $fine = match (setting('fees.fine_type', 'fixed')) {
            'fixed' => $amount,
            'percent' => $this->percentOf($base, $amount),
            'per_day' => $amount * ($daysLate - $grace),
            default => 0,
        };

        if (setting('fees.fine_cap_enforce', false)) {
            $fine = min($fine, $this->fineCap($base, $daysLate));
        }

        return max(0, $fine);
    }

    /**
     * Fine projected for payment after the due date (printed on the voucher as "payable after due date").
     */
    public function projectedFine(int $base, CarbonInterface $dueDate): int
    {
        $grace = (int) setting('fees.fine_after_days', 0);

        return $this->fine($base, $dueDate, Carbon::parse($dueDate)->addDays($grace + 1));
    }

    /**
     * Regulatory cap: e.g. 5% of the fee within 30 days late, 10% within 60 days.
     */
    public function fineCap(int $base, int $daysLate): int
    {
        $pct = $daysLate <= 30 ? (float) setting('fees.fine_cap_30_percent', 5) : (float) setting('fees.fine_cap_60_percent', 10);

        return $this->percentOf($base, $pct);
    }

    /**
     * Warnings when the configured fine rule can exceed the cap on a typical monthly fee.
     *
     * @return list<string>
     */
    public function fineRuleWarnings(int $typicalFee): array
    {
        if ($typicalFee <= 0 || setting('fees.fine_type') === 'none') {
            return [];
        }
        $warnings = [];
        $due = Carbon::create(2026, 1, 10);
        foreach ([15 => 30, 45 => 60] as $days => $window) {
            $fine = $this->fine($typicalFee, $due, $due->copy()->addDays($days + (int) setting('fees.fine_after_days', 0)));
            $cap = $this->fineCap($typicalFee, $days);
            if ($fine > $cap) {
                $warnings[] = __('A payment :d days late would be fined :f on a fee of :fee — more than the :p% cap (:cap).', [
                    'd' => $days, 'f' => money($fine), 'fee' => money($typicalFee),
                    'p' => $window === 30 ? setting('fees.fine_cap_30_percent') : setting('fees.fine_cap_60_percent'), 'cap' => money($cap),
                ]);
            }
        }

        return $warnings;
    }

    /**
     * Percentage increase from one amount to another (for the annual fee increase helper).
     */
    public function increasePercent(int $old, int $new): ?float
    {
        if ($old <= 0) {
            return null;
        }

        return round(($new - $old) * 100 / $old, 1);
    }
}
