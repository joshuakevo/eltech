<?php

namespace App\Services;

use App\Models\FinancialPeriod;
use App\Models\Loan;
use App\Models\LoanCorrection;
use App\Models\LoanInterestCharge;
use App\Models\LoanRepayment;
use App\Models\LoanRun;
use App\Models\SavingsTransaction;
use App\Models\Transaction;
use App\Models\LoanSchedule;
use App\Models\SavingsAccount;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Day-based loan interest, charged on each due date by Run Loans:
 *
 *   interest = outstanding principal × annual rate × days since last charge ÷ 365
 *
 * The charge is added to outstanding interest (no journal — interest is booked when
 * recovered). The installment is then recovered from the member's savings: the loan's
 * fixed installment amount, interest first and the rest principal; interest above the
 * installment is carried forward to the next due date.
 *
 * Loan state:
 *   interest_accrued_to   date interest is charged up to (NULL = not yet converted)
 *   interest_carried      charged interest not yet on an installment
 *   installment_amount    fixed installment
 *   schedule.interest_charged   installment's interest is real (true) or a projection (false);
 *                         projections are not owed and not part of outstanding interest.
 * outstanding_interest = unpaid interest on charged installments + interest_carried.
 *
 * Flat loans (interest_method = flat): each installment is charged the same flat interest,
 * principal × rate × months per installment ÷ 12 (Loan::flatPeriodInterest), instead of by days, so
 * installments stay equal. Early settlement charges one full flat installment for the period it falls in.
 * Overdue interest after maturity and lock-up interest stay by days.
 */
class LoanInterestService
{
    /** Loans brought over from the old system start day-based interest from this date. */
    public const TRANSFER_DATE = '2026-07-31';

    /**
     * The cut-off before which a loan's installments belong to the old system (no interest, no penalties):
     * 31/07/2026, except for loans marked backdated_interest (e.g. a top-up back-dated before go-live), which
     * count from their own start.
     */
    public static function transferDateFor(?Loan $loan): string
    {
        return $loan && $loan->backdated_interest ? '1900-01-01' : self::TRANSFER_DATE;
    }

    /** True while preview() runs: nothing it writes may outlive the rollback. */
    private bool $previewing = false;

    public function __construct(
        protected LoanService $loans,
        protected SavingsService $savings,
    ) {}

    // ── Conversion ──────────────────────────────────────────────────────────

    /**
     * Moves a loan onto day-based interest, counting from the latest of: disbursement, the
     * 31/07/2026 transfer date, or an applied balance correction's as-at date. For loans that
     * existed at the transfer, outstanding interest is interest already charged at that date and
     * is carried into the first run. Every installment after that is caught up by days on the run.
     * $before is kept for callers; installments are never pre-charged at scheduled amounts.
     */
    public function convert(Loan $loan, Carbon $before): array
    {
        $rows = $loan->schedules()->orderBy('installment_no')->get();
        $oldInterest = (float) $loan->outstanding_interest;

        $baseline = $loan->disbursement_date->copy()->startOfDay();
        $transfer = Carbon::parse(self::transferDateFor($loan));
        if ($baseline->lt($transfer)) {
            $baseline = $transfer->copy();
        }

        $correction = LoanCorrection::where('loan_id', $loan->id)->where('status', 'applied')->latest('id')->first();
        $fromCorrection = $correction && $correction->as_at_date->gte($baseline);
        if ($fromCorrection) {
            $baseline = $correction->as_at_date->copy()->startOfDay();
        }

        $chargedUnpaid = 0;
        $prepaidInterest = 0;
        foreach ($rows as $row) {
            $charged = $row->due_date->lte($baseline);
            if ($charged) {
                $chargedUnpaid += max(0, $row->interest_due - $row->interest_paid);
            } elseif ($row->interest_paid > 0) {
                // Interest paid ahead on an installment not yet charged: becomes a credit
                // against the next charges.
                $prepaidInterest += $row->interest_paid;
                $row->interest_paid = 0;
            }
            $row->interest_charged = $charged;
            $row->save();
        }

        // Loans that existed at the transfer (or were corrected): their outstanding interest is the
        // interest already charged at the baseline -- carry it (less what sits on installments due
        // by then, already counted). It is net of anything repaid since, so no further deduction.
        // Loans disbursed after the transfer owed nothing at disbursement; their old outstanding
        // interest was pre-scheduled future interest, so only interest paid ahead is carried (as a credit).
        $transferred = $fromCorrection || $loan->disbursement_date->lt($transfer);
        $carried = $transferred
            ? round(max(0, $oldInterest - $chargedUnpaid), 2)
            : round(-$prepaidInterest, 2);

        $uncharged = $rows->filter(fn ($r) => !$r->interest_charged)->values();
        $unattached = $this->unattachedPrincipal($loan, $rows);
        if ($uncharged->isEmpty()) {
            $installment = 0;
        } elseif ($fromCorrection && $correction->installment_amount > 0) {
            $installment = (float) $correction->installment_amount;   // chosen on the correction
        } elseif (!$fromCorrection && $uncharged->count() > 1) {
            $installment = (float) $uncharged->first()->total_due;   // keep the installment members know
        } elseif ($loan->isFlatInterest()) {
            $installment = $unattached / $uncharged->count() + $loan->flatPeriodInterest();   // equal flat installments
        } else {
            $installment = $this->annuity($unattached, (float) $loan->interest_rate, $uncharged->count(), $this->stepMonths($loan));
        }

        $loan->forceFill([
            'interest_accrued_to' => $baseline->toDateString(),
            'interest_carried'    => $carried,
            'installment_amount'  => round($installment, 2),
            'outstanding_interest'=> round(max(0, $chargedUnpaid + $carried), 2),
        ])->save();

        $this->rebalance($loan);

        return [
            'baseline'     => $baseline->toDateString(),
            'old_interest' => round($oldInterest, 2),
            'new_interest' => round((float) $loan->outstanding_interest, 2),
            'carried'      => $carried,
            'installment'  => round($installment, 2),
            'from_correction' => $fromCorrection,
        ];
    }

    /** Sets up a newly disbursed loan: nothing charged yet, installments are projections. */
    /**
     * Switch a loan's back-dated mode on/off and rebuild its day-based interest from the start of its latest
     * correction / top-up (on) or from 31/07/2026 (off). Allowed only while nothing has been run or repaid since that
     * start, so the rebuild is exact: no Run Loans steps, no repayments after the as-at date.
     */
    public function setBackdated(Loan $loan, bool $on): void
    {
        DB::transaction(function () use ($loan, $on) {
            $loan = Loan::with('product')->whereKey($loan->id)->lockForUpdate()->firstOrFail();
            $fail = fn ($m) => throw ValidationException::withMessages(['backdated' => $m]);
            if ($loan->isLockedUp() || !in_array($loan->status, ['active', 'defaulted'], true)) {
                $fail('Only running loans (not Locked-Up) can be switched.');
            }
            if ((bool) $loan->backdated_interest === $on) {
                $fail($on ? 'This loan already counts from its start date.' : 'This loan already counts from 31/07/2026.');
            }
            $correction = LoanCorrection::where('loan_id', $loan->id)->where('status', 'applied')->latest('id')->first();
            $start = $correction ? $correction->as_at_date->copy() : $loan->disbursement_date?->copy();
            if (!$start || $start->gte(Carbon::parse(self::TRANSFER_DATE))) {
                $fail('The loan starts after 31/07/2026 — interest already counts from its start.');
            }
            $since = $correction?->created_at;
            if (LoanRun::where('loan_id', $loan->id)->where('status', 'applied')->when($since, fn ($q) => $q->where('created_at', '>=', $since))->exists()) {
                $fail('Run Loans has processed this loan since it started. Undo those runs first.');
            }
            if (LoanRepayment::where('loan_id', $loan->id)->where('payment_date', '>', $start->toDateString())->exists()) {
                $fail('Repayments have been recorded since the start date. Reverse them first.');
            }

            // Back to the as-at position: nothing charged, interest owed = the interest carried in at the start
            $carried = $correction ? round((float) $correction->new_interest, 2) : round((float) $loan->interest_carried, 2);
            $loan->schedules()->update(['interest_charged' => false]);
            $loan->forceFill([
                'backdated_interest' => $on, 'interest_accrued_to' => null, 'installment_amount' => null,
                'outstanding_interest' => $carried,
            ])->save();
            $this->convert($loan->fresh(), $start->copy()->addDay());

            \App\Models\AuditLog::record('loan_backdated_interest', "{$loan->loan_number}: interest and penalties now count from "
                . ($on ? $start->format('d/m/Y') . ' (back-dated, before the 31/07/2026 transfer)' : '31/07/2026 (transfer cut-off)'), 'loans');
        });
    }

    public function initialiseNewLoan(Loan $loan): void
    {
        $first = $loan->schedules()->orderBy('installment_no')->first();
        $loan->forceFill([
            'interest_accrued_to'  => $loan->disbursement_date->toDateString(),
            'interest_carried'     => 0,
            'installment_amount'   => $first ? round((float) $first->total_due, 2) : 0,
            'outstanding_interest' => 0,
        ])->save();
        $loan->schedules()->update(['interest_charged' => false]);
        $this->rebalance($loan);
    }

    // ── Charging ────────────────────────────────────────────────────────────

    /**
     * Early settlement as at $date: interest already charged and unpaid (incl. carried) plus
     * outstanding principal × rate × days since the last charge ÷ 365 — the same formula Run Loans
     * uses. Loans not yet on day-based interest are converted inside a rolled-back transaction.
     */
    public function settlementQuote(Loan $loan, Carbon $date): array
    {
        DB::beginTransaction();
        $this->previewing = true;
        try {
            $loan = Loan::find($loan->id);
            if (!$loan->isDayBasedInterest()) {
                $this->convert($loan, $date);
                $loan->refresh();
            }
            $from = $loan->interest_accrued_to ? $loan->interest_accrued_to->copy()->startOfDay() : $date->copy()->startOfDay();
            $to   = $date->copy()->startOfDay();
            $si   = $this->settlementInterest($loan, $from, $to);
            $prin = round((float) $loan->outstanding_principal, 2);
            $accrued = $si['amount'];
            $owed = round(max(0, (float) $loan->outstanding_interest), 2);

            return ['principal' => $prin, 'interest_owed' => $owed, 'accrued' => $accrued, 'days' => $si['days'],
                'from' => $from->toDateString(), 'rate' => (float) $loan->interest_rate, 'interest' => round($owed + $accrued, 2),
                'working' => $si['working']];
        } finally {
            DB::rollBack();
            $this->previewing = false;
        }
    }

    /**
     * Charge interest from the last charge to $date as carried interest, so a settlement repayment
     * clears it. Logged in loan_interest_charges. $earlySettlement: flat loans are charged a full flat
     * installment per period (settlementInterest); otherwise (e.g. lock-up) always by days.
     */
    public function chargeForSettlement(Loan $loan, Carbon $date, bool $earlySettlement = false): ?array
    {
        $from = $loan->interest_accrued_to?->copy()->startOfDay();
        $to   = $date->copy()->startOfDay();
        if (!$from || !$to->gt($from)) {
            return null;
        }
        $days    = $from->diffInDays($to);
        $rate    = (float) $loan->interest_rate;
        $prin    = round((float) $loan->outstanding_principal, 2);
        $accrued = $earlySettlement
            ? $this->settlementInterest($loan, $from, $to)['amount']
            : round($prin * $rate / 100 * $days / 365, 2);
        $row     = $loan->schedules()->where('interest_charged', false)->orderBy('installment_no')->first()
            ?? $loan->schedules()->orderByDesc('installment_no')->first();
        $carriedBefore = round((float) $loan->interest_carried, 2);

        $loan->forceFill([
            'outstanding_interest' => round((float) $loan->outstanding_interest + $accrued, 2),
            'interest_carried'     => round($carriedBefore + $accrued, 2),
            'interest_accrued_to'  => $to->toDateString(),
        ])->save();

        if ($row && !$this->previewing) {
            LoanInterestCharge::create([
                'loan_id' => $loan->id, 'loan_schedule_id' => $row->id,
                'from_date' => $from->toDateString(), 'to_date' => $to->toDateString(), 'days' => $days,
                'principal' => $prin, 'rate' => $rate, 'amount' => $accrued,
                'carried_before' => $carriedBefore, 'carried_after' => round($carriedBefore + $accrued, 2),
                'created_by' => auth()->id(),
            ]);
        }
        return ['days' => $days, 'accrued' => $accrued, 'from' => $from->toDateString(), 'to' => $to->toDateString()];
    }

    /**
     * Interest for one installment period: the flat amount for flat loans (when the period has
     * days and principal is still owed), otherwise principal × rate × days ÷ 365.
     */
    private function periodInterest(Loan $loan, float $principal, int $days): float
    {
        if ($days <= 0 || $principal <= 0) {
            return 0.0;
        }
        if ($loan->isFlatInterest()) {
            return $loan->flatPeriodInterest();
        }

        return round($principal * (float) $loan->interest_rate / 100 * $days / 365, 2);
    }

    /**
     * Interest for an early settlement from $from to $to. Days-based loans: principal × rate × days ÷ 365.
     * Flat loans: one full flat installment for every installment period the date reaches into
     * (installments due by the date and not yet charged, plus the period the date falls in); after
     * the last installment, the days past it are charged by days like overdue interest.
     */
    private function settlementInterest(Loan $loan, Carbon $from, Carbon $to): array
    {
        $days = $to->gt($from) ? $from->diffInDays($to) : 0;
        $prin = round((float) $loan->outstanding_principal, 2);
        $rate = (float) $loan->interest_rate;
        $byDays = fn (int $d) => round($prin * $rate / 100 * $d / 365, 2);
        if ($days === 0 || !$loan->isFlatInterest()) {
            return ['amount' => $byDays($days), 'days' => $days, 'periods' => 0,
                'working' => "{$days} days from " . $from->format('d M Y') . ' (' . number_format($prin, 0) . " × {$rate}% × days ÷ 365)"];
        }

        $uncharged = $loan->schedules()->where('interest_charged', false)->orderBy('installment_no')->get();
        $reached   = $uncharged->filter(fn ($r) => $r->due_date->copy()->startOfDay()->lte($to));
        $periods   = $reached->count();
        $lastDue   = $reached->isNotEmpty() ? $reached->last()->due_date->copy()->startOfDay() : $from;
        $overDays  = 0;
        if ($to->gt($lastDue)) {
            if ($uncharged->count() > $periods) {
                $periods++;                                   // the period the date falls in, charged in full
            } else {
                $overDays = $lastDue->diffInDays($to);        // past the last installment: by days
            }
        }
        $flat   = $loan->flatPeriodInterest();
        $amount = round($periods * $flat + $byDays($overDays), 2);
        $working = $periods . ' flat installment' . ($periods === 1 ? '' : 's') . ' × ' . number_format($flat, 0)
            . ' (' . number_format((float) $loan->principal, 0) . " × {$rate}% × " . $this->stepMonths($loan) . ' ÷ 12)'
            . ($overDays > 0 ? " + {$overDays} days after the last installment" : '');

        return ['amount' => $amount, 'days' => $days, 'periods' => $periods, 'working' => $working];
    }

    /** Charges interest for the period ending on this installment's due date. */
    public function charge(Loan $loan, LoanSchedule $row): array
    {
        $from    = $loan->interest_accrued_to->copy()->startOfDay();
        $to      = $row->due_date->copy()->startOfDay();
        $days    = $to->gt($from) ? $from->diffInDays($to) : 0;
        $rate    = (float) $loan->interest_rate;
        $prin    = round((float) $loan->outstanding_principal, 2);
        $accrued = $this->periodInterest($loan, $prin, $days);

        $rows   = $loan->schedules()->orderBy('installment_no')->get();
        $isLast = $rows->filter(fn ($r) => !$r->interest_charged && $r->id !== $row->id)->isEmpty();
        $unattached = $this->unattachedPrincipal($loan, $rows, $row->id);

        $carriedBefore = round((float) $loan->interest_carried, 2);
        $pool = $carriedBefore + $accrued;
        $emi  = (float) $loan->installment_amount;

        $interestDue  = $isLast ? max(0, $pool) : max(0, min($pool, $emi));
        $carriedAfter = round($pool - $interestDue, 2);
        $principal    = $isLast ? $unattached : min($unattached, max(0, $emi - $interestDue));

        $row->forceFill([
            'interest_due'     => round($interestDue + $row->interest_paid, 2),
            'principal_due'    => round($principal + $row->principal_paid, 2),
            'interest_charged' => true,
        ]);
        $row->total_due = round($row->principal_due + $row->interest_due, 2);
        $row->status    = $this->status($row);
        $row->save();

        $loan->forceFill([
            'outstanding_interest' => round((float) $loan->outstanding_interest + $accrued, 2),
            'interest_carried'     => $carriedAfter,
            'interest_accrued_to'  => $to->toDateString(),
        ])->save();

        $charge = $this->previewing ? null : LoanInterestCharge::create([
            'loan_id' => $loan->id, 'loan_schedule_id' => $row->id,
            'from_date' => $from->toDateString(), 'to_date' => $to->toDateString(), 'days' => $days,
            'principal' => $prin, 'rate' => $rate, 'amount' => $accrued,
            'carried_before' => $carriedBefore, 'carried_after' => $carriedAfter,
            'created_by' => auth()->id(),
        ]);

        $this->rebalance($loan);

        return [
            'charge_id' => $charge?->id, 'schedule_id' => $row->id,
            'installment_no' => $row->installment_no, 'due_date' => $to->toDateString(),
            'from' => $from->toDateString(), 'days' => $days, 'principal' => $prin, 'accrued' => $accrued,
            'carried_before' => $carriedBefore, 'interest_due' => round($interestDue, 2),
            'principal_due' => round($principal, 2), 'carried_after' => $carriedAfter,
        ];
    }

    /**
     * Re-projects installments not yet charged so their principal sums to the loan's
     * remaining principal (fixed installment, interest projected by days; last takes the rest).
     */
    public function rebalance(Loan $loan): void
    {
        $rows = $loan->schedules()->orderBy('installment_no')->get();
        $uncharged = $rows->filter(fn ($r) => !$r->interest_charged)->values();
        if ($uncharged->isEmpty()) {
            $this->chargedBalances($rows);
            return;
        }

        $balance = $this->unattachedPrincipal($loan, $rows);
        $prev    = $loan->interest_accrued_to->copy()->startOfDay();
        $rate    = (float) $loan->interest_rate;
        $emi     = (float) $loan->installment_amount;
        $n       = $uncharged->count();

        foreach ($uncharged as $i => $row) {
            $days = $row->due_date->gt($prev) ? $prev->diffInDays($row->due_date) : 0;
            $proj = $this->periodInterest($loan, max(0, $balance), $days);
            $p    = $i === $n - 1 ? $balance : min($balance, max(0, round($emi - $proj, 2)));
            $p    = round(max(0, $p), 2);
            $balance = round($balance - $p, 2);

            $row->principal_due = round($p + $row->principal_paid, 2);
            $row->interest_due  = round($proj + $row->interest_paid, 2);
            $row->total_due     = round($row->principal_due + $row->interest_due, 2);
            $row->balance_after = max(0, $balance);
            $row->status        = $this->status($row);
            $row->save();
            $prev = $row->due_date->copy()->startOfDay();
        }

        $this->chargedBalances($rows);
    }

    /**
     * Balance after each charged installment: a charge fixes the installment's principal, so
     * its stored projection is stale. Uncharged rows are set by rebalance() and agree with this.
     */
    private function chargedBalances(Collection $rows): void
    {
        $running = round($rows->sum('principal_due'), 2);
        foreach ($rows as $row) {
            $running = round($running - $row->principal_due, 2);
            if ($row->interest_charged && abs((float) $row->balance_after - max(0, $running)) > 0.005) {
                $row->balance_after = max(0, $running);
                $row->save();
            }
        }
    }

    // ── Run Loans ───────────────────────────────────────────────────────────

    /**
     * Runs a loan for a date: converts it if needed, then for every installment due on or
     * before the date that hasn't been charged — charge interest, then recover what is due
     * from savings (dated the installment's due date).
     */
    public function run(Loan $loan, Carbon $date, ?string $batch = null): array
    {
        $batch ??= (string) Str::uuid();
        return DB::transaction(function () use ($loan, $date, $batch) {
            $loan = Loan::with('client', 'product')->whereKey($loan->id)->lockForUpdate()->firstOrFail();
            $snapshot = $this->snapshot($loan);   // before conversion: undoing the first step un-converts
            $result = [
                'loan_id' => $loan->id, 'conversion' => null, 'steps' => [], 'errors' => [],
                'before'  => ['principal' => round($loan->outstanding_principal, 2), 'interest' => round($loan->outstanding_interest, 2)],
            ];

            if ($loan->isLockedUp() || !in_array($loan->status, ['active', 'defaulted'], true)) {
                $result['errors'][] = 'Only active or defaulted loans (not Locked-Up) are run.';
                return $result;
            }

            if (!$loan->isDayBasedInterest()) {
                $result['conversion'] = $this->convert($loan, $date);
                $loan->refresh();
            }

            $due = $loan->schedules()->where('interest_charged', false)
                ->where('due_date', '<=', $date->toDateString())->orderBy('installment_no')->get();

            foreach ($due as $row) {
                $day = $row->due_date->toDateString();
                if (!FinancialPeriod::isOpen($day)) {
                    $result['errors'][] = 'The financial period for ' . $row->due_date->format('M Y') . ' is closed — reopen it to run this loan.';
                    break;
                }
                $step = $this->charge($loan, $row->fresh());
                $loan->refresh();
                $step['recovery'] = $this->recover($loan, $row->due_date->copy());
                $loan->refresh();
                // Not fully paid on its due date (savings short): the installment is penalised
                $step['penalty'] = $this->loans->chargeLatePenalties($loan, $day, true);
                $this->record($batch, $loan, $date, $row->due_date, $snapshot, $step);
                $snapshot = $this->snapshot($loan);
                $result['steps'][] = $step;
            }

            // Past the last installment and still owing principal: interest keeps running on the
            // overdue balance -- charge the days since the last charge onto the final installment.
            if (!$result['errors'] && $this->isPastLastInstallment($loan) && (float) $loan->outstanding_principal > 0.01
                && $loan->interest_accrued_to->lt($date)) {
                if (!FinancialPeriod::isOpen($date->toDateString())) {
                    $result['errors'][] = 'The financial period for ' . $date->format('M Y') . ' is closed — reopen it to run this loan.';
                } else {
                    $step = $this->chargeOverdue($loan, $date);
                    $loan->refresh();
                    $step['recovery'] = $this->recover($loan, $date->copy());
                    $loan->refresh();
                    // Past maturity: less than an installment paid since the last due day → this period's penalty
                    $overduePenalty = $this->loans->chargeOverduePeriodPenalty($loan, $date->toDateString(), $step['from'], 'run');
                    $step['penalty'] = $overduePenalty->amount ?? 0;
                    $step['overdue_penalty_id'] = $overduePenalty->id ?? null;
                    $loan->refresh();
                    $this->record($batch, $loan, $date, $date, $snapshot, $step);
                    $snapshot = $this->snapshot($loan);
                    $result['steps'][] = $step;
                    $due->push(true);   // a charge happened: skip the "recover only" pass below
                }
            }

            // Already-charged installments still unpaid (e.g. savings were short last time).
            if (!$due->count() && !$result['errors']) {
                $expected = $this->expectedDue($loan, $date);
                if ($expected > 0.01) {
                    $step = ['installment_no' => null, 'due_date' => $date->toDateString(), 'accrued' => 0, 'days' => 0,
                        'recovery' => $this->recover($loan, $date->copy())];
                    $loan->refresh();
                    if (($step['recovery']['recovered'] ?? 0) > 0) {
                        $this->record($batch, $loan, $date, $date, $snapshot, $step);
                    }
                    $result['steps'][] = $step;
                }
            }

            $result['after'] = ['principal' => round($loan->outstanding_principal, 2), 'interest' => round($loan->outstanding_interest, 2), 'status' => $loan->status];
            return $result;
        });
    }

    /** What run() would do, without saving anything (runs it and rolls back). */
    public function preview(Loan $loan, Carbon $date): array
    {
        $this->previewing = true;
        DB::beginTransaction();
        try {
            return $this->run($loan, $date);
        } catch (\Throwable $e) {
            return ['loan_id' => $loan->id, 'steps' => [], 'conversion' => null, 'errors' => [$e->getMessage()],
                'before' => ['principal' => round($loan->outstanding_principal, 2), 'interest' => round($loan->outstanding_interest, 2)]];
        } finally {
            DB::rollBack();
            $this->previewing = false;
        }
    }

    /** Unpaid principal + interest on charged installments due on or before the date. */
    public function expectedDue(Loan $loan, Carbon $asOf): float
    {
        return round($loan->schedules()->where('interest_charged', true)
            ->where('due_date', '<=', $asOf->toDateString())->get()
            ->sum(fn ($r) => max(0, $r->principal_due - $r->principal_paid) + max(0, $r->interest_due - $r->interest_paid)), 2);
    }

    /** Recovers what is due from the member's savings (as much as the balance on that date allows). */
    private function recover(Loan $loan, Carbon $date): array
    {
        $expected = $this->expectedDue($loan, $date);
        $out = ['expected' => $expected, 'available' => 0, 'recovered' => 0, 'account' => null, 'note' => null];
        if ($expected < 0.01) {
            $out['note'] = 'Nothing due';
            return $out;
        }

        $account = $this->savingsAccountFor($loan, $date);
        if (!$account) {
            $out['note'] = $this->chosenAccountId($loan) ? 'Chosen savings account is not active' : 'No active savings account';
            return $out;
        }
        // The product minimum balance is kept unless the member allows recovery from it (down to 0)
        $usesMinimum = $this->usesMinimum($loan);
        $floor = $usesMinimum ? 0 : (float) ($account->product->minimum_balance ?? 0);
        $available = max(0, round($this->savings->balanceAsOf($account, $date->toDateString()) - $floor, 2));
        $out['floor'] = $floor;
        $out['available'] = $available;
        $out['account']   = $account->account_number;

        $total  = $this->loans->amountOwed($loan, $date->toDateString());
        $amount = round(min($expected, $available, $total), 2);
        if ($amount < 1) {
            $out['note'] = 'Insufficient savings';
            return $out;
        }

        $withdrawal = $this->savings->withdraw($account, $amount, $date->toDateString(), "Loan repayment - {$loan->loan_number}", null, 0.0, loanRecovery: $usesMinimum);
        $repayment = $this->loans->processRepayment($loan->fresh(), [
            'amount'         => $amount,
            'payment_date'   => $date->toDateString(),
            'payment_method' => 'savings',
            'reference'      => 'LR-' . $loan->loan_number . '-' . $date->format('Ymd') . '-' . now()->format('His') . substr((string) microtime(true), -3),
            'notes'          => 'Run Loans recovery',
        ]);
        $repayment->update(['savings_transaction_id' => $withdrawal->id]);
        $this->savings->recalculateLedger($account->fresh());

        $out['recovered']     = $amount;
        $out['savings_tx_id'] = $withdrawal->id;
        $out['withdrawal_tx'] = $withdrawal->transaction_id;
        $out['account_id']    = $account->id;
        $out['repayment_id']  = $repayment->id;
        $out['repayment_tx']  = $repayment->transaction_id;
        $out['note'] = $amount + 0.01 < $expected ? 'Partly recovered' : 'Recovered';
        return $out;
    }

    /**
     * The savings account Run Loans recovers from: the one the member chose (clients.loan_recovery_savings_account_id —
     * that account only, never another, e.g. to keep the Interest Wallet untouched; null if it is no longer active),
     * otherwise the member's active account with the most available on the date.
     */
    public function savingsAccountFor(Loan $loan, Carbon $date): ?SavingsAccount
    {
        if ($chosen = $this->chosenAccountId($loan)) {
            return SavingsAccount::with('product')->where('client_id', $loan->client_id)->where('status', 'active')->find($chosen);
        }
        $accounts = SavingsAccount::with('product')->where('client_id', $loan->client_id)->where('status', 'active')->get();
        $usesMinimum = $this->usesMinimum($loan);
        return $accounts->sortByDesc(fn ($a) => $this->savings->balanceAsOf($a, $date->toDateString()) - ($usesMinimum ? 0 : (float) ($a->product->minimum_balance ?? 0)))->first();
    }

    /** Member setting: the savings account Run Loans must recover from (null = automatic). */
    private function chosenAccountId(Loan $loan): ?int
    {
        $id = \App\Models\Client::where('id', $loan->client_id)->value('loan_recovery_savings_account_id');

        return $id ? (int) $id : null;
    }

    /** Member setting: may Run Loans recover from the savings minimum balance? */
    private function usesMinimum(Loan $loan): bool
    {
        return (bool) \App\Models\Client::where('id', $loan->client_id)->value('loan_recovery_uses_minimum');
    }

    /** Every installment has been charged (the loan is past its last due date). */
    private function isPastLastInstallment(Loan $loan): bool
    {
        return !$loan->schedules()->where('interest_charged', false)->exists() && $loan->schedules()->exists();
    }

    /**
     * Overdue interest after the last installment: outstanding principal × rate × days ÷ 365
     * from the last charge to the run date, added (with any carried interest) to the final
     * installment so it is part of what is due and recovered.
     */
    private function chargeOverdue(Loan $loan, Carbon $date): array
    {
        $row     = $loan->schedules()->orderByDesc('installment_no')->first();
        $from    = $loan->interest_accrued_to->copy()->startOfDay();
        $to      = $date->copy()->startOfDay();
        $days    = $from->diffInDays($to);
        $rate    = (float) $loan->interest_rate;
        $prin    = round((float) $loan->outstanding_principal, 2);
        $accrued = round($prin * $rate / 100 * $days / 365, 2);
        $carriedBefore = round((float) $loan->interest_carried, 2);
        $add = round($accrued + max(0, $carriedBefore), 2);

        $row->interest_due = round($row->interest_due + $add, 2);
        $row->total_due    = round($row->principal_due + $row->interest_due, 2);
        $row->status       = $this->status($row);
        $row->save();

        $loan->forceFill([
            'outstanding_interest' => round((float) $loan->outstanding_interest + $accrued, 2),
            'interest_carried'     => min(0, $carriedBefore),
            'interest_accrued_to'  => $to->toDateString(),
        ])->save();

        $charge = $this->previewing ? null : LoanInterestCharge::create([
            'loan_id' => $loan->id, 'loan_schedule_id' => $row->id,
            'from_date' => $from->toDateString(), 'to_date' => $to->toDateString(), 'days' => $days,
            'principal' => $prin, 'rate' => $rate, 'amount' => $accrued,
            'carried_before' => $carriedBefore, 'carried_after' => min(0, $carriedBefore),
            'created_by' => auth()->id(),
        ]);

        return [
            'charge_id' => $charge?->id, 'schedule_id' => $row->id, 'overdue' => true,
            'installment_no' => $row->installment_no, 'due_date' => $to->toDateString(),
            'from' => $from->toDateString(), 'days' => $days, 'principal' => $prin, 'accrued' => $accrued,
            'carried_before' => $carriedBefore, 'interest_due' => $add, 'principal_due' => 0, 'carried_after' => min(0, $carriedBefore),
        ];
    }

    // ── Run records & undo ──────────────────────────────────────────────────

    private function snapshot(Loan $loan): array
    {
        return [
            // Raw stored values: casting dates to Carbon and back through JSON shifts them by the timezone.
            'loan' => collect($loan->getAttributes())->only(['outstanding_principal', 'outstanding_interest', 'outstanding_penalty', 'status',
                'interest_accrued_to', 'interest_carried', 'installment_amount', 'penalty_brought_forward'])->all(),
            'schedules' => $loan->schedules()->orderBy('installment_no')->get()
                ->map(fn ($s) => collect($s->getAttributes())->except(['id', 'created_at', 'updated_at'])->all())->all(),
            'repayment_ids' => LoanRepayment::where('loan_id', $loan->id)->orderBy('id')->pluck('id')->all(),
            'correction_id' => LoanCorrection::where('loan_id', $loan->id)->where('status', 'applied')->max('id'),
        ];
    }

    private function record(string $batch, Loan $loan, Carbon $runDate, Carbon $dueDate, array $snapshot, array $step): void
    {
        if ($this->previewing) {
            return;
        }
        $rec = $step['recovery'] ?? [];
        LoanRun::create([
            'batch' => $batch, 'loan_id' => $loan->id, 'run_date' => $runDate->toDateString(), 'due_date' => $dueDate->toDateString(),
            'loan_schedule_id' => $step['schedule_id'] ?? null, 'interest_charge_id' => $step['charge_id'] ?? null,
            'repayment_id' => $rec['repayment_id'] ?? null, 'repayment_transaction_id' => $rec['repayment_tx'] ?? null,
            'savings_transaction_id' => $rec['savings_tx_id'] ?? null, 'withdrawal_transaction_id' => $rec['withdrawal_tx'] ?? null,
            'savings_account_id' => $rec['account_id'] ?? null,
            'accrued' => $step['accrued'] ?? 0, 'recovered' => $rec['recovered'] ?? 0,
            'overdue_penalty_id' => $step['overdue_penalty_id'] ?? null,
            'snapshot' => $snapshot, 'created_by' => auth()->id(),
        ]);
    }

    /** Throws if this run step can't be undone cleanly. */
    public function assertUndoable(LoanRun $run): void
    {
        if ($run->status !== 'applied') {
            throw ValidationException::withMessages(['run' => 'This run has already been undone.']);
        }
        if (LoanRun::where('loan_id', $run->loan_id)->where('status', 'applied')->where('id', '>', $run->id)->exists()) {
            throw ValidationException::withMessages(['run' => 'A later run exists on this loan — undo that first.']);
        }
        // Compare as integers: the production driver returns some ids as strings.
        $expected = collect($run->snapshot['repayment_ids'] ?? [])->push($run->repayment_id)->filter()->map(fn ($id) => (int) $id)->sort()->values()->all();
        $now = LoanRepayment::where('loan_id', $run->loan_id)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        if ($now !== $expected) {
            throw ValidationException::withMessages(['run' => 'Repayments on this loan were added or removed after this run — undo is no longer exact.']);
        }
        if (LoanPenaltyWaiverService::waivedSince((int) $run->loan_id, $run->created_at)) {
            throw ValidationException::withMessages(['run' => 'A penalty was waived on this loan after this run — undo the waiver first (loan page).']);
        }
        if (\App\Models\LoanLockup::where('loan_id', $run->loan_id)->where('status', 'executed')->where('executed_at', '>', $run->created_at)->exists()) {
            throw ValidationException::withMessages(['run' => 'The loan was locked up after this run — undo the lock-up first.']);
        }
        $correction = LoanCorrection::where('loan_id', $run->loan_id)->where('status', 'applied')->max('id');
        if ($correction != ($run->snapshot['correction_id'] ?? null)) {
            throw ValidationException::withMessages(['run' => 'The loan balance was corrected after this run — undo that correction first.']);
        }
    }

    /** Removes everything a run step created and restores the loan + schedule from before it. */
    public function undo(LoanRun $run): void
    {
        DB::transaction(function () use ($run) {
            $run  = LoanRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $this->assertUndoable($run);
            $loan = Loan::whereKey($run->loan_id)->lockForUpdate()->firstOrFail();

            if ($run->repayment_id) {
                LoanRepayment::whereKey($run->repayment_id)->delete();
            }
            $this->deleteJournal($run->repayment_transaction_id);
            if ($run->savings_transaction_id) {
                SavingsTransaction::whereKey($run->savings_transaction_id)->delete();
            }
            $this->deleteJournal($run->withdrawal_transaction_id);
            if ($run->savings_account_id && ($acc = SavingsAccount::find($run->savings_account_id))) {
                $this->savings->recalculateLedger($acc);
            }
            if ($run->interest_charge_id) {
                LoanInterestCharge::whereKey($run->interest_charge_id)->delete();
            }
            if ($run->overdue_penalty_id) {
                \App\Models\LoanOverduePenalty::whereKey($run->overdue_penalty_id)->delete();   // schedule penalty restored from the snapshot below
            }

            $loan->schedules()->delete();
            foreach ($run->snapshot['schedules'] ?? [] as $attrs) {
                LoanSchedule::create($attrs);
            }
            $loan->forceFill($run->snapshot['loan'])->save();

            $run->update(['status' => 'undone', 'undone_at' => now(), 'undone_by' => auth()->id()]);
            \App\Models\AuditLog::record('loan_run_undone', "Undid Run Loans step for {$loan->loan_number} due {$run->due_date->toDateString()} (charged " . number_format($run->accrued, 2) . ', recovered ' . number_format($run->recovered, 2) . ')', 'loans');
        });
    }

    /** Undoes every applied step of the given runs, newest first, per loan. Returns [undone, errors]. */
    public function undoMany($runs): array
    {
        $done = 0; $errors = [];
        foreach ($runs->sortByDesc('id') as $run) {
            try {
                $this->undo($run);
                $done++;
            } catch (\Throwable $e) {
                $msg = $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage();
                $errors[] = ($run->loan?->loan_number ?? "Loan #{$run->loan_id}") . ': ' . $msg;
            }
        }
        return [$done, $errors];
    }

    /** Deletes a journal and its reversal (lines go with it). */
    private function deleteJournal(?int $id): void
    {
        if (!$id || !($tx = Transaction::find($id))) {
            return;
        }
        if ($tx->reversed_by) {
            Transaction::whereKey($tx->reversed_by)->delete();
        }
        $tx->delete();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** Principal not yet assigned to a charged installment. */
    private function unattachedPrincipal(Loan $loan, Collection $rows, ?int $excludeId = null): float
    {
        $onCharged = $rows->filter(fn ($r) => $r->interest_charged && $r->id !== $excludeId)
            ->sum(fn ($r) => max(0, $r->principal_due - $r->principal_paid));
        return round(max(0, (float) $loan->outstanding_principal - $onCharged), 2);
    }

    private function status(LoanSchedule $row): string
    {
        $paid = $row->principal_paid >= $row->principal_due - 0.01 && $row->interest_paid >= $row->interest_due - 0.01;
        return match (true) {
            $paid                                               => 'paid',
            $row->due_date->lt(now()->startOfDay())             => 'overdue',
            $row->principal_paid > 0 || $row->interest_paid > 0 => 'partial',
            default                                             => 'pending',
        };
    }

    private function stepMonths(Loan $loan): int
    {
        return \App\Models\Loan::stepMonthsFor($loan->repayment_frequency);
    }

    private function annuity(float $principal, float $annualRate, int $n, int $step): float
    {
        if ($n <= 0) return $principal;
        $r = $annualRate / 100 * $step / 12;
        return $r == 0 ? $principal / $n : $principal * ($r * pow(1 + $r, $n)) / (pow(1 + $r, $n) - 1);
    }
}
