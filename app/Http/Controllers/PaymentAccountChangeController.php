<?php

namespace App\Http\Controllers;

use App\Models\TransactionLine;
use App\Services\PaymentAccountChangeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Accounting → Change Payment Account: move journal lines from one payment account to another (e.g. loans disbursed
 * from Cash on Hand that really went out by mobile money / bank). One line from the journal page, or many at once here.
 */
class PaymentAccountChangeController extends Controller
{
    public function __construct(protected PaymentAccountChangeService $service) {}

    public function index(Request $request)
    {
        $accounts = $this->service->paymentAccounts();
        $from = $request->input('from_date', now()->startOfYear()->toDateString());
        $to = $request->input('to_date', now()->toDateString());
        $accountId = $request->input('account_id', optional($accounts->firstWhere('account_code', '1001'))->id);
        $kind = $request->input('kind', 'loan_disbursement');

        $lines = collect();
        if ($accountId) {
            $q = TransactionLine::with('transaction', 'account')
                ->where('account_id', $accountId)
                ->whereHas('transaction', function ($t) use ($from, $to, $kind, $request) {
                    $t->whereBetween('date', [$from, $to])->whereNull('reversed_by')->whereNull('reversal_of');
                    match ($kind) {
                        'loan_disbursement' => $t->where('module', 'loan')->where('description', 'like', 'Loan disbursement%'),
                        'loan_repayment'    => $t->where('module', 'loan')->where('description', 'like', '%repayment%'),
                        'loan_topup'        => $t->where('module', 'loan_topup'),
                        'savings'           => $t->where('module', 'savings'),
                        default             => null,
                    };
                    if ($s = trim((string) $request->input('search'))) {
                        $t->where(fn ($w) => $w->where('description', 'like', "%{$s}%")->orWhere('reference', 'like', "%{$s}%"));
                    }
                });
            $lines = $q->get()->sortBy(fn ($l) => $l->transaction->date->format('Ymd') . str_pad($l->transaction_id, 10, '0', STR_PAD_LEFT))->values();
        }

        return view('transactions.payment-account', compact('accounts', 'lines', 'from', 'to', 'accountId', 'kind'));
    }

    /** Bulk: move the ticked lines to the chosen account. */
    public function bulk(Request $request)
    {
        $request->validate(['line_ids' => 'required|array|min:1', 'line_ids.*' => 'integer', 'account_id' => 'required|integer']);
        $done = 0;
        $skipped = [];
        foreach (TransactionLine::with('transaction', 'account')->whereIn('id', $request->line_ids)->get() as $line) {
            try {
                DB::transaction(fn () => $this->service->change($line, (int) $request->account_id));
                $done++;
            } catch (ValidationException $e) {
                $skipped[] = ($line->transaction->reference ?? '#' . $line->id) . ': ' . collect($e->errors())->flatten()->first();
            }
        }
        $msg = "{$done} line(s) moved to the new payment account.";
        return back()->with($done ? 'success' : 'error', $msg . ($skipped ? ' Skipped — ' . implode(' | ', array_slice($skipped, 0, 5)) : ''));
    }

    /** One line, from the journal page. */
    public function update(Request $request, TransactionLine $line)
    {
        $request->validate(['account_id' => 'required|integer']);
        try {
            $this->service->change($line->load('transaction', 'account'), (int) $request->account_id);
        } catch (ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }
        return back()->with('success', 'Payment account changed. Amounts and member records are unchanged.');
    }
}
