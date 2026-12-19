<?php

namespace App\Services\Fees;

use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\Family;
use App\Models\Payment;
use App\Models\Voucher;
use App\Services\StudentImporter;
use App\Support\SheetReader;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Matches bank statement credits to vouchers/families: by voucher number, then family code
 * (consumer number), then by a unique amount. The accountant confirms in bulk.
 */
class BankReconciler
{
    public function __construct(protected PaymentService $payments, protected FeeLedger $ledger) {}

    /**
     * @return array<string, array{label: string, guess: list<string>}>
     */
    public static function fields(): array
    {
        return [
            'date' => ['label' => 'Date', 'guess' => ['transaction date', 'txn date', 'value date', 'posting date', 'date']],
            'description' => ['label' => 'Description', 'guess' => ['description', 'narration', 'particulars', 'details', 'remarks', 'transaction details']],
            'reference' => ['label' => 'Reference', 'guess' => ['reference', 'ref no', 'ref', 'cheque no', 'instrument', 'transaction id', 'tran id', 'chq']],
            'credit' => ['label' => 'Credit / deposit amount', 'guess' => ['credit', 'deposit', 'credit amount', 'cr', 'amount']],
        ];
    }

    /**
     * @param  list<string>  $header
     * @return array<string, string>
     */
    public static function guessMapping(array $header): array
    {
        $norm = array_map(fn ($h) => strtolower(trim($h)), $header);
        $out = [];
        $used = [];
        foreach (static::fields() as $field => $def) {
            $out[$field] = '';
            foreach ($def['guess'] as $g) {
                foreach ($norm as $i => $h) {
                    if (! in_array($i, $used, true) && ($h === $g || ($g !== 'cr' && str_contains($h, $g)))) {
                        $out[$field] = (string) $i;
                        $used[] = $i;
                        break 2;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Read the statement and store its credit lines, already matched.
     *
     * @param  array<string, string>  $mapping
     */
    public function import(string $path, int $headerIndex, array $mapping, string $fileName, ?string $bank = null): BankStatement
    {
        return DB::transaction(function () use ($path, $headerIndex, $mapping, $fileName, $bank) {
            $statement = BankStatement::query()->create(['file_name' => $fileName, 'bank' => $bank, 'uploaded_by' => auth()->id()]);
            $n = 0;
            foreach (SheetReader::rows($path) as $i => $row) {
                if ($i <= $headerIndex) {
                    continue;
                }
                $get = fn (string $f) => ($mapping[$f] ?? '') === '' ? null : ($row[(int) $mapping[$f]] ?? null);
                $amount = SheetReader::money($get('credit'));
                if ($amount <= 0) {
                    continue; // debits, totals and blank lines
                }
                $n++;
                $line = $statement->lines()->create([
                    'line_no' => $i + 1,
                    'txn_date' => StudentImporter::parseDate($get('date')),
                    'description' => mb_substr(trim((string) $get('description')), 0, 250) ?: null,
                    'reference' => mb_substr(trim((string) $get('reference')), 0, 100) ?: null,
                    'amount' => $amount,
                ]);
                $this->match($line);
            }
            $statement->update(['row_count' => $n, 'matched_count' => $statement->lines()->where('match_status', 'matched')->count()]);

            return $statement;
        });
    }

    public function match(BankStatementLine $line): void
    {
        $text = trim(($line->description ?? '').' '.($line->reference ?? ''));
        $result = ['match_status' => 'unmatched', 'match_reason' => null, 'voucher_id' => null, 'family_id' => null];

        // Already recorded? (same bank reference and amount)
        if ($line->reference && Payment::query()->where('reference', $line->reference)->where('amount', $line->amount)->where('status', 'active')->exists()) {
            $line->update(['match_status' => 'duplicate', 'match_reason' => __('A payment with this reference is already recorded.')]);

            return;
        }

        // 1. Voucher number in the narration / reference.
        if (preg_match_all('/(?<!\d)(\d{9})(?!\d)/', $text, $m)) {
            $voucher = Voucher::query()->whereIn('number', $m[1])->first();
            if ($voucher) {
                $current = $this->currentVoucher($voucher->family_id) ?? $voucher;
                $result = $this->compare($line, $voucher->family_id, $current, __('Voucher :no found in narration', ['no' => $voucher->number]));
            }
        }

        // 2. Family code / consumer number.
        if ($result['family_id'] === null && preg_match('/\bF-?\s?(\d{1,5})\b/i', $text, $fm)) {
            $family = Family::query()->where('code', 'F-'.str_pad($fm[1], 5, '0', STR_PAD_LEFT))->first();
            if ($family) {
                $result = $this->compare($line, $family->id, $this->currentVoucher($family->id), __('Family code :c found in narration', ['c' => $family->code]));
            }
        }

        // 3. Unique amount among open vouchers.
        if ($result['family_id'] === null) {
            $candidates = Voucher::query()->whereIn('status', Voucher::OPEN)
                ->when($line->txn_date, fn ($q) => $q->where('issue_date', '<=', $line->txn_date->toDateString()))
                ->where(fn ($q) => $q->where('total', $line->amount)->orWhereRaw('total + fine_after_due = ?', [$line->amount]))
                ->limit(2)->get();
            if ($candidates->count() === 1) {
                $v = $candidates->first();
                $result = ['match_status' => 'suggested', 'match_reason' => __('Only voucher :no has exactly this amount', ['no' => $v->number]), 'voucher_id' => $v->id, 'family_id' => $v->family_id];
            } elseif ($candidates->count() > 1) {
                $result['match_reason'] = __('Several vouchers have this amount — choose the family.');
            }
        }

        $line->update($result);
    }

    protected function currentVoucher(int $familyId): ?Voucher
    {
        return Voucher::query()->where('family_id', $familyId)->whereIn('status', Voucher::OPEN)->orderByDesc('month')->first();
    }

    /**
     * @return array{match_status: string, match_reason: string, voucher_id: int|null, family_id: int}
     */
    protected function compare(BankStatementLine $line, int $familyId, ?Voucher $voucher, string $reason): array
    {
        $expected = array_filter([
            $voucher?->total, $voucher?->totalAfterDue(), $this->ledger->outstanding($familyId),
            $voucher ? $this->payments->payableToday($voucher, $line->txn_date ?? now()) : null,
        ]);
        $exact = in_array($line->amount, array_map('intval', $expected), true);

        return [
            'match_status' => $exact ? 'matched' : 'suggested',
            'match_reason' => $exact ? $reason : $reason.' — '.__('amount differs from what is due'),
            'voucher_id' => $voucher?->id,
            'family_id' => $familyId,
        ];
    }

    /**
     * Record payments for the chosen lines.
     *
     * @param  list<int>  $lineIds
     */
    public function confirm(array $lineIds, string $method = 'bank_deposit'): int
    {
        $count = 0;
        $lines = BankStatementLine::query()->whereIn('id', $lineIds)->whereIn('match_status', ['matched', 'suggested'])->whereNull('payment_id')->whereNotNull('family_id')->get();
        foreach ($lines as $line) {
            DB::transaction(function () use ($line, $method) {
                $family = Family::query()->findOrFail($line->family_id);
                $payment = $this->payments->record($family, $line->amount, [
                    'method' => $method,
                    'reference' => $line->reference ?: 'STMT-'.$line->bank_statement_id.'-'.$line->line_no,
                    'paid_on' => ($line->txn_date ?? now())->toDateString(),
                    'voucher_id' => $line->voucher_id,
                    'notes' => mb_substr((string) $line->description, 0, 250) ?: null,
                    'bank_statement_line_id' => $line->id,
                ]);
                $line->update(['match_status' => 'confirmed', 'payment_id' => $payment->id]);
            });
            $count++;
        }

        return $count;
    }

    public function assign(BankStatementLine $line, int $familyId): void
    {
        $voucher = $this->currentVoucher($familyId);
        $line->update(['family_id' => $familyId, 'voucher_id' => $voucher?->id, 'match_status' => 'suggested', 'match_reason' => __('Chosen by hand')]);
    }

    public static function parseDate(mixed $v): ?Carbon
    {
        $d = StudentImporter::parseDate($v);

        return $d ? Carbon::parse($d) : null;
    }
}
