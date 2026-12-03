<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\LoanPenaltyWaiver;
use App\Models\LoanSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Waive (forgive) a loan's installment penalties — late / short installments and overdue periods.
 * A penalty not charged yet is charged first (so it is never charged again), then the waived part is recorded in
 * loan_schedules.penalty_waived: owed = penalty_charged − penalty_paid − penalty_waived. No journal — a penalty only
 * becomes income (4004) when it is paid. Each waiver is kept with its reason and lines, and can be undone.
 * Penalty brought forward from the old system is edited with the loan's Penalty b/f button instead.
 */
class LoanPenaltyWaiverService
{
    public function __construct(protected LoanService $loans) {}

    /**
     * Installment penalties that can be waived as at a date.
     * @return array<int, array{schedule: LoanSchedule, owed: float, charged: bool}>
     */
    public function waivable(Loan $loan, ?string $asOf = null): array
    {
        $asOf ??= now()->toDateString();
        $breakdown = $this->loans->penaltyBreakdown($loan, $asOf);
        if (!$breakdown) {
            return [];
        }
        $rows = [];
        foreach (LoanSchedule::whereIn('id', array_keys($breakdown))->orderBy('installment_no')->get() as $s) {
            $owed = round((float) $breakdown[$s->id], 2);
            if ($owed > 0.005) {
                $rows[$s->id] = ['schedule' => $s, 'owed' => $owed, 'charged' => (float) $s->penalty_charged > 0];
            }
        }
        return $rows;
    }

    /** @param array<int|string, float|string|null> $amounts schedule id => amount to waive */
    public function waive(Loan $loan, string $date, array $amounts, string $reason): LoanPenaltyWaiver
    {
        return DB::transaction(function () use ($loan, $date, $amounts, $reason) {
            $loan = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();
            $date = Carbon::parse($date)->toDateString();
            if ($date > now()->toDateString()) {
                throw ValidationException::withMessages(['waiver' => 'The waiver date cannot be in the future.']);
            }
            $waivable = $this->waivable($loan, $date);
            $lines = [];
            foreach ($amounts as $sid => $amt) {
                $amt = round((float) $amt, 2);
                if ($amt <= 0) {
                    continue;
                }
                $row = $waivable[(int) $sid] ?? null;
                if (!$row) {
                    throw ValidationException::withMessages(['waiver' => 'One of the installments has no penalty to waive any more. Reload the page.']);
                }
                if ($amt - $row['owed'] > 0.005) {
                    throw ValidationException::withMessages(['waiver' => 'Installment ' . $row['schedule']->installment_no . ': you can waive at most ' . number_format($row['owed'], 2) . '.']);
                }
                $s = LoanSchedule::whereKey($row['schedule']->id)->lockForUpdate()->first();
                $chargedNow = false;
                if ((float) $s->penalty_charged <= 0) {
                    // Not charged yet (overdue, unpaid): charge it now so it is never charged again, then waive it
                    $s->forceFill(['penalty_charged' => $row['owed'], 'penalty_charged_on' => $date, 'penalty_source' => 'late'])->save();
                    $chargedNow = true;
                }
                $s->forceFill(['penalty_waived' => round((float) $s->penalty_waived + $amt, 2)])->save();
                $lines[] = ['schedule_id' => (int) $s->id, 'installment_no' => (int) $s->installment_no, 'amount' => $amt,
                    'charged_now' => $chargedNow, 'charged_amount' => $chargedNow ? $row['owed'] : null];
            }
            if (!$lines) {
                throw ValidationException::withMessages(['waiver' => 'Tick at least one installment and enter an amount to waive.']);
            }
            $total = round(array_sum(array_column($lines, 'amount')), 2);
            $loan->forceFill(['outstanding_penalty' => round(max(0, (float) $loan->outstanding_penalty - $total), 2)])->save();

            $waiver = LoanPenaltyWaiver::create([
                'loan_id' => $loan->id, 'waive_date' => $date, 'amount' => $total, 'reason' => $reason,
                'lines' => $lines, 'status' => 'applied', 'created_by' => auth()->id(),
            ]);
            AuditLog::record('loan_penalty_waived', "Waived penalty " . number_format($total, 2) . " on {$loan->loan_number} (installments "
                . implode(', ', array_column($lines, 'installment_no')) . "). Reason: {$reason}", 'loans');

            // Waiving the last thing owed closes the loan
            $this->loans->closeIfSettled($loan->fresh(), $date);

            return $waiver;
        });
    }

    /** Why this waiver can't be undone (null = it can). */
    public function undoBlockReason(LoanPenaltyWaiver $waiver): ?string
    {
        if ($waiver->status !== 'applied') {
            return 'This waiver is no longer applied.';
        }
        foreach ($waiver->lines as $l) {
            $s = LoanSchedule::where('id', $l['schedule_id'])->where('loan_id', $waiver->loan_id)->first();
            if (!$s || (float) $s->penalty_waived + 0.005 < (float) $l['amount']) {
                return 'The schedule was rebuilt after this waiver (correction, top-up or Run Loans undo), so it can no longer be undone.';
            }
        }
        return null;
    }

    public function undo(LoanPenaltyWaiver $waiver): void
    {
        DB::transaction(function () use ($waiver) {
            $waiver = LoanPenaltyWaiver::whereKey($waiver->id)->lockForUpdate()->firstOrFail();
            if ($reason = $this->undoBlockReason($waiver)) {
                throw ValidationException::withMessages(['waiver' => $reason]);
            }
            foreach ($waiver->lines as $l) {
                $s = LoanSchedule::whereKey($l['schedule_id'])->lockForUpdate()->first();
                $fill = ['penalty_waived' => round(max(0, (float) $s->penalty_waived - (float) $l['amount']), 2)];
                // A penalty charged only by this waiver goes back to "not charged yet" (unless paid since)
                if (!empty($l['charged_now']) && (float) $s->penalty_paid < 0.005 && abs((float) $s->penalty_charged - (float) $l['charged_amount']) < 0.005) {
                    $fill += ['penalty_charged' => 0, 'penalty_charged_on' => null, 'penalty_source' => null];
                }
                $s->forceFill($fill)->save();
            }
            $loan = Loan::whereKey($waiver->loan_id)->lockForUpdate()->first();
            $fill = ['outstanding_penalty' => round((float) $loan->outstanding_penalty + (float) $waiver->amount, 2)];
            if ($loan->status === 'closed') {
                $fill['status'] = $loan->isLockedUp() ? 'defaulted' : 'active';   // the penalty is owed again
            }
            $loan->forceFill($fill)->save();
            $waiver->update(['status' => 'reversed', 'reversed_at' => now(), 'reversed_by' => auth()->id()]);
            AuditLog::record('loan_penalty_waiver_undone', 'Undid penalty waiver of ' . number_format($waiver->amount, 2) . " on {$loan->loan_number}", 'loans');
        });
    }

    /** True when a waiver was applied on this loan after the moment (Run Loans undo can't restore across it). */
    public static function waivedSince(int $loanId, $since): bool
    {
        return LoanPenaltyWaiver::where('loan_id', $loanId)->where('status', 'applied')->where('created_at', '>', $since)->exists();
    }
}
