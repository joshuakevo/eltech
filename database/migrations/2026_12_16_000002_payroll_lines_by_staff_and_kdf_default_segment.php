<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Segments for income / expense lines (user decision 16/12/2026):
 *  1. Payroll journals posted before the change had one pooled line per expense account. Split the
 *     gross pay (5003 / 5103), employer NSSF (5104), transport (5110) and lunch (4007) lines into one
 *     line per employee tagged to the staff member's client, so salaries count under that staff
 *     member's segment. Only split where the employees' amounts add up to the pooled line exactly.
 *  2. Every income / expense account with no default segment defaults to KDF; staff re-tag lines on
 *     Segment Check (a line's member or tag still comes first).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->splitPayroll();
        $this->defaultToKdf();
    }

    public function down(): void
    {
        // Not reversible: the split lines carry the same amounts as the pooled ones.
    }

    private function splitPayroll(): void
    {
        $journals = DB::table('transactions')->where('module', 'payroll')->whereNotNull('module_id')->get(['id', 'module_id']);
        if ($journals->isEmpty()) {
            return;
        }
        $accountIds = DB::table('accounts')->whereIn('account_code', ['5003', '5103', '5104', '5110', '4007'])
            ->pluck('id', 'account_code');

        foreach ($journals as $tx) {
            $items = DB::table('payroll_items')
                ->leftJoin('employees', 'employees.id', '=', 'payroll_items.employee_id')
                ->leftJoin('savings_accounts', 'savings_accounts.id', '=', 'payroll_items.savings_account_id')
                ->leftJoin('clients', 'clients.id', '=', DB::raw('COALESCE(employees.client_id, savings_accounts.client_id)'))
                ->where('payroll_items.payroll_run_id', $tx->module_id)
                ->select('payroll_items.*', DB::raw('COALESCE(employees.client_id, savings_accounts.client_id) as staff_client'),
                    DB::raw("TRIM(CONCAT(COALESCE(clients.first_name,''),' ',COALESCE(clients.last_name,''))) as staff_name"))
                ->get();
            if ($items->isEmpty()) {
                continue;
            }

            // account code => [client id => amount], debit side unless lunch.
            $parts = [];
            $names = [];
            foreach ($items as $it) {
                $client = (int) $it->staff_client ?: 0;
                $gross  = (float) $it->basic_salary + (float) $it->allowances;
                $code   = ($it->pay_type ?: 'salary') === 'commission' ? '5103' : '5003';
                foreach ([$code => $gross, '5104' => (float) $it->nssf_employer, '5110' => (float) $it->transport, '4007' => (float) $it->lunch] as $c => $amt) {
                    if (round($amt, 2) != 0) {
                        $parts[$c][$client] = ($parts[$c][$client] ?? 0) + $amt;
                        $names[$client] = $it->staff_name ?: null;
                    }
                }
            }

            DB::transaction(function () use ($tx, $parts, $accountIds, $names) {
                foreach ($parts as $code => $byClient) {
                    $accountId = $accountIds[$code] ?? null;
                    if (!$accountId) {
                        continue;
                    }
                    $credit = (string) $code === '4007';
                    $pooled = DB::table('transaction_lines')->where('transaction_id', $tx->id)
                        ->where('account_id', $accountId)->whereNull('client_id')->get();
                    if ($pooled->count() !== 1) {
                        continue;
                    }
                    $line  = $pooled->first();
                    $total = (float) ($credit ? $line->credit : $line->debit);
                    if (abs($total - array_sum($byClient)) > 0.009 || (float) ($credit ? $line->debit : $line->credit) != 0) {
                        continue;
                    }
                    $base = preg_replace('/\s+—\s+.*$/u', '', (string) $line->description) ?: (string) $line->description;
                    foreach ($byClient as $client => $amt) {
                        $who = $client && !empty($names[$client]) ? " — {$names[$client]}" : '';
                        DB::table('transaction_lines')->insert([
                            'transaction_id' => $tx->id,
                            'account_id'     => $accountId,
                            'client_id'      => $client ?: null,
                            'segment_id'     => $line->segment_id,
                            'debit'          => $credit ? 0 : round($amt, 2),
                            'credit'         => $credit ? round($amt, 2) : 0,
                            'description'    => $base . $who,
                            'created_at'     => $line->created_at,
                            'updated_at'     => now(),
                        ]);
                    }
                    DB::table('transaction_lines')->where('id', $line->id)->delete();
                }
            });
        }
    }

    private function defaultToKdf(): void
    {
        $kdf = DB::table('client_segments')->whereRaw('UPPER(TRIM(name)) = ?', ['KDF'])->value('id');
        if (!$kdf) {
            return;
        }
        DB::table('accounts')->whereIn('account_type', ['revenue', 'expense'])->whereNull('segment_id')
            ->update(['segment_id' => $kdf, 'updated_at' => now()]);
    }
};
