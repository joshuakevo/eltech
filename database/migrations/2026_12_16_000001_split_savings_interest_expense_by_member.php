<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Savings interest runs posted the interest expense as one line for all members, so it counted under no segment.
 * Splits that line into one expense line per member (tagged client_id), from the run's own lines. Same account,
 * same total: amounts and balances do not change. Runs whose lines don't add up to the posted expense are left.
 */
return new class extends Migration
{
    public function up(): void
    {
        $journals = DB::table('transactions')->where('module', 'savings_interest')->whereNotNull('module_id')->get(['id', 'module_id']);
        foreach ($journals as $tx) {
            $pooled = DB::table('transaction_lines')->where('transaction_id', $tx->id)
                ->whereNull('client_id')->where('debit', '>', 0)->where('credit', 0)->get();
            if ($pooled->count() !== 1) {
                continue;
            }
            $line = $pooled->first();
            $runLines = DB::table('savings_interest_run_lines as l')
                ->join('savings_accounts as a', 'a.id', '=', 'l.savings_account_id')
                ->where('l.savings_interest_run_id', $tx->module_id)->where('l.interest', '>', 0)
                ->get(['l.client_id', 'l.interest', 'a.account_number']);
            if ($runLines->isEmpty() || abs($runLines->sum('interest') - (float) $line->debit) > 0.01) {
                continue;
            }
            DB::transaction(function () use ($line, $runLines) {
                $base = preg_replace('/\s*\(\d+ accounts\)$/', '', (string) $line->description);
                foreach ($runLines as $r) {
                    DB::table('transaction_lines')->insert([
                        'transaction_id' => $line->transaction_id,
                        'account_id'     => $line->account_id,
                        'client_id'      => $r->client_id,
                        'segment_id'     => null,
                        'debit'          => round((float) $r->interest, 2),
                        'credit'         => 0,
                        'description'    => "{$base} - {$r->account_number}",
                        'created_at'     => $line->created_at,
                        'updated_at'     => now(),
                    ]);
                }
                DB::table('transaction_lines')->where('id', $line->id)->delete();
            });
        }
    }

    public function down(): void
    {
        // Not reversed: the per-member lines are the same expense, split.
    }
};
