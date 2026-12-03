<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Loan;
use App\Models\LoanSchedule;
use App\Models\SavingsAccount;
use App\Models\SavingsTransaction;
use App\Models\Client;
use App\Models\MemberShare;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ReconcileData extends Command
{
    protected $signature   = 'eltech:reconcile {--dry-run : Show what would change without saving}';
    protected $description = 'Recalculate all denormalized fields from source of truth and fix any drift';

    private bool $dryRun   = false;
    private int  $fixed    = 0;
    private int  $ok       = 0;

    public function handle(): int
    {
        $this->dryRun = $this->option('dry-run');

        if ($this->dryRun) {
            $this->warn('DRY RUN — no changes will be saved.');
        }

        $this->line('');
        $this->reconcileSavingsBalances();
        $this->reconcileLoanScheduleStatuses();
        $this->reconcileLoanOutstandingBalances();
        $this->reconcileMemberShareStatuses();
        $this->reconcileClientMembershipStatuses();

        $this->line('');
        $this->info("Done. Fixed: {$this->fixed}  |  Already correct: {$this->ok}");

        return self::SUCCESS;
    }

    // -----------------------------------------------------------------------
    // 1. Savings account balances — source of truth: the full savings_transactions
    //    ledger, walked in true chronological order (not just the latest row's
    //    cached balance_after, which is itself only correct if every transaction
    //    was ever entered in date order -- backdated entries, routine here for
    //    loan repayments and late deposits, leave every later-dated transaction's
    //    stored balance stale. SavingsService now keeps this self-consistent on
    //    every new deposit/withdraw; this rebuilds it for existing data.)
    // -----------------------------------------------------------------------
    private function reconcileSavingsBalances(): void
    {
        $this->info('Checking savings account balances...');

        SavingsAccount::all()->each(function (SavingsAccount $account) {
            $rows = SavingsTransaction::where('savings_account_id', $account->id)
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->get();

            $running    = 0.0;
            $rowChanged = false;

            foreach ($rows as $row) {
                $before  = $running;
                $amount  = abs((float) $row->amount);
                $running = $row->transaction_type === 'withdrawal' ? $running - $amount : $running + $amount;

                if (abs((float) $row->balance_before - $before) > 0.005 || abs((float) $row->balance_after - $running) > 0.005) {
                    $rowChanged = true;
                    if (!$this->dryRun) {
                        $row->update(['balance_before' => $before, 'balance_after' => $running]);
                    }
                }
            }

            $stored = (float) $account->balance;

            if ($rowChanged || abs($running - $stored) > 0.005) {
                $this->warn("  [SAVINGS] {$account->account_number}: stored={$stored}  correct={$running}");
                if (!$this->dryRun) {
                    $account->update(['balance' => $running]);
                }
                $this->fixed++;
            } else {
                $this->ok++;
            }
        });
    }

    // -----------------------------------------------------------------------
    // 2. Loan schedule statuses — source of truth: principal_paid/interest_paid vs due
    // -----------------------------------------------------------------------
    private function reconcileLoanScheduleStatuses(): void
    {
        $this->info('Checking loan schedule statuses...');

        $today = Carbon::today()->toDateString();

        LoanSchedule::all()->each(function (LoanSchedule $s) use ($today) {
            $fullyPaid = ($s->principal_paid >= $s->principal_due) && ($s->interest_paid >= $s->interest_due);
            $partial   = !$fullyPaid && ($s->principal_paid > 0 || $s->interest_paid > 0);

            if ($fullyPaid) {
                $correct = 'paid';
            } elseif ($partial) {
                $correct = $s->due_date <= $today ? 'overdue' : 'partial';
            } else {
                $correct = $s->due_date < $today ? 'overdue' : 'pending';
            }

            if ($s->status !== $correct) {
                $this->warn("  [SCHEDULE] Loan #{$s->loan_id} Install #{$s->installment_no}: status={$s->status}  correct={$correct}");
                if (!$this->dryRun) {
                    $s->update(['status' => $correct]);
                }
                $this->fixed++;
            } else {
                $this->ok++;
            }
        });
    }

    // -----------------------------------------------------------------------
    // 3. Loan outstanding balances — source of truth: repayments + schedules
    // -----------------------------------------------------------------------
    private function reconcileLoanOutstandingBalances(): void
    {
        $this->info('Checking loan outstanding balances...');

        Loan::whereIn('status', ['active', 'defaulted'])->each(function (Loan $loan) {
            // Principal: prefer the loan's own schedule (source of truth for legacy/
            // rebuilt loans, whose repayment progress lives in
            // loan_schedules.principal_paid, not in the loan_repayments table -- many
            // loans have zero loan_repayments rows despite real payment history on
            // their schedule). Fall back to principal minus loan_repayments only when
            // the loan has no schedule rows to read from.
            $scheduleRemaining = DB::table('loan_schedules')
                ->where('loan_id', $loan->id)
                ->whereIn('status', ['pending', 'partial', 'overdue'])
                ->selectRaw('COALESCE(SUM(principal_due - principal_paid), 0) as rem')
                ->first();
            // A fully paid schedule has no open rows but is still the source of truth (0 left) — never fall
            // back to principal − repayments for it: that ignores balance corrections / transfers and reopens
            // closed loans (LN-NK00144: 50,000,000 − 30,230,558 repaid after its 31/07 correction).
            $hasSchedule = DB::table('loan_schedules')->where('loan_id', $loan->id)->exists();

            if ($hasSchedule) {
                $correctPrincipal = max(0, (float) $scheduleRemaining->rem);

                // Interest = sum of (interest_due - interest_paid) across unpaid/partial schedules.
                // Day-based loans: only charged installments count (others hold projections),
                // plus interest carried forward.
                $correctInterest = max(0, (float) DB::table('loan_schedules')
                    ->where('loan_id', $loan->id)
                    ->whereIn('status', ['pending', 'partial', 'overdue'])
                    ->when($loan->interest_accrued_to !== null, fn ($q) => $q->where('interest_charged', true))
                    ->selectRaw('COALESCE(SUM(interest_due - interest_paid), 0) as rem')
                    ->value('rem'));
                if ($loan->interest_accrued_to !== null) {
                    $correctInterest = max(0, $correctInterest + (float) $loan->interest_carried);
                }
            } else {
                // No schedule rows to reconcile against (e.g. opening-balance/locked-up
                // loans imported directly with a manually-set outstanding_interest and
                // never disbursed through the normal flow) -- leave both figures as-is
                // rather than zeroing interest out. (principal − repayments is wrong here too:
                // a locked-up loan keeps its original principal across corrections / transfers.)
                $correctPrincipal = (float) $loan->outstanding_principal;
                $correctInterest  = (float) $loan->outstanding_interest;
            }

            $updates = [];

            if (abs($correctPrincipal - (float) $loan->outstanding_principal) > 0.005) {
                $this->warn("  [LOAN] #{$loan->loan_number} principal: stored={$loan->outstanding_principal}  correct={$correctPrincipal}");
                $updates['outstanding_principal'] = $correctPrincipal;
                $this->fixed++;
            } else {
                $this->ok++;
            }

            if (abs($correctInterest - (float) $loan->outstanding_interest) > 0.005) {
                $this->warn("  [LOAN] #{$loan->loan_number} interest: stored={$loan->outstanding_interest}  correct={$correctInterest}");
                $updates['outstanding_interest'] = $correctInterest;
                $this->fixed++;
            } else {
                $this->ok++;
            }

            if ($updates && !$this->dryRun) {
                $loan->update($updates);
            }

            // Auto-close when nothing is owed — judged like a repayment (amountOwed: principal, charged interest,
            // penalty actually owed incl. b/f net of waivers), not by the stored outstanding_penalty, which goes stale.
            if ($correctPrincipal <= 0.01 && $correctInterest <= 0.01) {
                $check = $this->dryRun ? $loan->forceFill($updates) : $loan->fresh();
                if (app(\App\Services\LoanService::class)->closeIfSettled($check, null, $this->dryRun)) {
                    $this->warn("  [LOAN] #{$loan->loan_number} closed (nothing owed)");
                    $this->fixed++;
                }
            }
        });
    }

    // -----------------------------------------------------------------------
    // 4. Member share statuses — source of truth: amount_paid vs share_value
    // -----------------------------------------------------------------------
    private function reconcileMemberShareStatuses(): void
    {
        $this->info('Checking member share statuses...');

        MemberShare::all()->each(function (MemberShare $share) {
            $paid  = (float) $share->amount_paid;
            $total = (float) $share->share_value;

            $correct = match(true) {
                $paid <= 0        => 'unpaid',
                $paid >= $total   => 'paid',
                default           => 'partial',
            };

            if ($share->status !== $correct) {
                $this->warn("  [SHARE] #{$share->share_number}: status={$share->status}  correct={$correct}");
                if (!$this->dryRun) {
                    $share->update(['status' => $correct]);
                }
                $this->fixed++;
            } else {
                $this->ok++;
            }
        });
    }

    // -----------------------------------------------------------------------
    // 5. Client membership fee status — source of truth: membership_fee_paid vs membership_fee
    // -----------------------------------------------------------------------
    private function reconcileClientMembershipStatuses(): void
    {
        $this->info('Checking client membership fee statuses...');

        Client::all()->each(function (Client $client) {
            $paid  = (float) $client->membership_fee_paid;
            $total = (float) $client->membership_fee;

            $correct = match(true) {
                $paid <= 0      => 'unpaid',
                $paid >= $total => 'paid',
                default         => 'partial',
            };

            if ($client->membership_fee_status !== $correct) {
                $this->warn("  [CLIENT] {$client->client_number} {$client->name}: status={$client->membership_fee_status}  correct={$correct}");
                if (!$this->dryRun) {
                    $client->update(['membership_fee_status' => $correct]);
                }
                $this->fixed++;
            } else {
                $this->ok++;
            }
        });
    }
}
