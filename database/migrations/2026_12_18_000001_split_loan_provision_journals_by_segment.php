<?php

use App\Models\LoanProvision;
use App\Services\LoanProvisionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Provision journals posted before 18/12/2026 had one expense + one provision line for the whole run. Split each posted
 * run's journal into one pair per segment (LoanProvisionService::segmentJournalLines) — same accounts, same total, only
 * the lines change. Skipped where the journal was reversed or its net doesn't equal the run's adjustment.
 */
return new class extends Migration
{
    public function up(): void
    {
        $service = app(LoanProvisionService::class);

        foreach (LoanProvision::where('status', 'posted')->whereNotNull('transaction_id')->orderBy('as_at_date')->orderBy('id')->get() as $run) {
            $tx = DB::table('transactions')->where('id', $run->transaction_id)->first();
            if (!$tx || $tx->reversed_by || $tx->reversal_of) {
                continue;
            }
            $old = DB::table('transaction_lines')->where('transaction_id', $tx->id)->get();
            if ($old->count() !== 2 || $old->contains(fn ($l) => $l->client_id || $l->segment_id)) {
                continue;   // already split, or changed by hand
            }
            $expense   = $old->first(fn ($l) => ($run->adjustment > 0) === ((float) $l->debit > 0));
            $provision = $old->first(fn ($l) => $l !== $expense);
            if (!$expense || !$provision) {
                continue;
            }
            $net = (float) $expense->debit - (float) $expense->credit;
            if (abs($net - (float) $run->adjustment) > 0.009) {
                continue;
            }

            $new = $service->segmentJournalLines($run, (float) $run->adjustment, (string) $tx->description, (int) $expense->account_id, (int) $provision->account_id);
            $dr  = round(array_sum(array_column($new, 'debit')), 2);
            $cr  = round(array_sum(array_column($new, 'credit')), 2);
            if (abs($dr - $cr) > 0.009 || !$new) {
                continue;
            }

            DB::transaction(function () use ($tx, $old, $new) {
                DB::table('transaction_lines')->whereIn('id', $old->pluck('id'))->delete();
                foreach ($new as $l) {
                    DB::table('transaction_lines')->insert([
                        'transaction_id' => $tx->id,
                        'account_id'     => $l['account_id'],
                        'client_id'      => null,
                        'segment_id'     => $l['segment_id'],
                        'debit'          => $l['debit'],
                        'credit'         => $l['credit'],
                        'description'    => $l['description'],
                        'created_at'     => $old->first()->created_at,
                        'updated_at'     => now(),
                    ]);
                }
            });
        }
    }

    public function down(): void
    {
        // Not reversible: same accounts and totals, only split by segment.
    }
};
