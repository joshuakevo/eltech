<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Client;
use App\Models\FixedDeposit;
use App\Models\FixedDepositProduct;
use App\Models\GroupTransaction;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\LoanRepayment;
use App\Models\MemberShare;
use App\Models\PayrollRun;
use App\Models\SavingsAccount;
use App\Models\SavingsProduct;
use App\Models\SavingsTransaction;
use App\Models\ShareTransaction;
use App\Models\Transaction;
use App\Models\TransactionLine;
use App\Services\AccountingService;
use App\Services\SavingsService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TransactionController extends Controller
{
    public function __construct(protected AccountingService $accountingService, protected SavingsService $savingsService) {}

    public function index(Request $request)
    {
        $accounts = Account::where('is_active', true)->orderBy('account_code')->get();

        // Default view is the current month to date; an explicit date wins over the default.
        $fromDate = $request->from_date ?: now()->startOfMonth()->toDateString();
        $toDate   = $request->to_date   ?: now()->toDateString();

        if ($request->filled('account_id')) {
            $account = Account::findOrFail($request->account_id);
            [$openingBalance, $ledgerRows] = $this->buildLedgerRows($account, $fromDate, $toDate, $request->reference);

            if ($request->format === 'pdf') {
                $pdf = Pdf::loadView('pdf.transactions-ledger', compact('account', 'fromDate', 'toDate', 'openingBalance', 'ledgerRows'))
                    ->setPaper('a4', 'portrait');
                return $pdf->download('journal-ledger-' . $account->account_code . '-' . now()->format('Y-m-d') . '.pdf');
            }

            return view('transactions.index', compact(
                'accounts', 'account', 'fromDate', 'toDate', 'openingBalance', 'ledgerRows'
            ) + ['transactions' => null]);
        }

        $query = Transaction::with('createdBy')
            ->withSum('lines', 'debit')
            ->where('date', '>=', $fromDate)
            ->where('date', '<=', $toDate)
            ->when($request->reference, fn($q) => $q->where('reference', 'like', "%{$request->reference}%"))
            ->latest('date');

        if ($request->format === 'pdf') {
            $all = (clone $query)->get();
            $pdf = Pdf::loadView('pdf.transactions-list', compact('all', 'fromDate', 'toDate'))
                ->setPaper('a4', 'landscape');
            return $pdf->download('journal-entries-' . now()->format('Y-m-d') . '.pdf');
        }

        $transactions = $query->paginate(30);

        return view('transactions.index', compact('accounts', 'transactions', 'fromDate', 'toDate') + [
            'account' => null, 'ledgerRows' => collect(), 'openingBalance' => 0,
        ]);
    }

    /**
     * @return array{0: float, 1: \Illuminate\Support\Collection} [openingBalance, ledgerRows]
     */
    private function buildLedgerRows(Account $account, string $fromDate, string $toDate, ?string $reference): array
    {
        $openingTotals = TransactionLine::join('transactions', 'transaction_lines.transaction_id', '=', 'transactions.id')
            ->where('transaction_lines.account_id', $account->id)
            ->where('transactions.date', '<', $fromDate)
            ->selectRaw('COALESCE(SUM(transaction_lines.debit), 0) as debit, COALESCE(SUM(transaction_lines.credit), 0) as credit')
            ->first();

        $openingBalance = $account->isDebitNormal()
            ? ($openingTotals->debit - $openingTotals->credit)
            : ($openingTotals->credit - $openingTotals->debit);

        $lines = TransactionLine::with('transaction.createdBy')
            ->join('transactions', 'transaction_lines.transaction_id', '=', 'transactions.id')
            ->where('transaction_lines.account_id', $account->id)
            ->where('transactions.date', '>=', $fromDate)
            ->where('transactions.date', '<=', $toDate)
            ->when($reference, fn($q) => $q->where('transactions.reference', 'like', "%{$reference}%"))
            ->orderBy('transactions.date')
            ->orderBy('transaction_lines.id')
            ->select('transaction_lines.*')
            ->get();

        $running    = $openingBalance;
        $ledgerRows = $lines->map(function ($line) use (&$running, $account) {
            $running += $account->isDebitNormal()
                ? ($line->debit - $line->credit)
                : ($line->credit - $line->debit);
            return ['line' => $line, 'balance' => $running];
        });

        return [$openingBalance, $ledgerRows];
    }

    public function create()
    {
        $accounts = Account::where('is_active', true)->orderBy('account_code')->get();
        $clients  = \App\Models\Client::orderBy('name')->get(['id', 'client_number', 'name']);
        $segments = \App\Models\ClientSegment::where('is_active', true)->orderBy('name')->get();
        $lineRows = $this->normalizedJournalLineRowsFromOld();

        return view('transactions.create', compact('accounts', 'clients', 'segments', 'lineRows'));
    }

    /**
     * @return list<array{account_id: string, client_id: string, segment_id: string, description: string, debit: string, credit: string}>
     */
    private function normalizedJournalLineRowsFromOld(): array
    {
        $default = ['account_id' => '', 'client_id' => '', 'segment_id' => '', 'description' => '', 'debit' => '0', 'credit' => '0'];
        $raw     = old('lines');
        if (!is_array($raw)) {
            return [$default, $default];
        }

        $lineRows = [];
        foreach (array_values($raw) as $row) {
            $lineRows[] = array_merge($default, is_array($row) ? $row : []);
        }
        while (count($lineRows) < 2) {
            $lineRows[] = $default;
        }

        return $lineRows;
    }

    public function store(Request $request)
    {
        $request->validate([
            'date'              => ['required', 'date', 'before_or_equal:today', new \App\Rules\DateInOpenPeriod()],
            'description'       => 'required|string|max:500',
            'reference'         => 'required|string|max:100|unique:transactions,reference',
            'lines'              => 'required|array|min:2',
            'lines.*.account_id' => 'required|exists:accounts,id',
            'lines.*.client_id'  => 'nullable|exists:clients,id',
            'lines.*.segment_id' => 'nullable|exists:client_segments,id',
            'lines.*.debit'      => 'required|numeric|min:0',
            'lines.*.credit'     => 'required|numeric|min:0',
        ]);

        $allLines = array_values($request->lines);
        $this->assertJournalSubLedgerTargetsExist($allLines);

        $lines = array_values(array_filter($request->lines, fn($l) => ($l['debit'] + $l['credit']) > 0));

        $transaction = $this->accountingService->post(
            $request->date,
            $request->description,
            $lines,
            'manual',
            null,
            $request->reference ?: null
        );

        // Automatically update sub-ledgers for any line tagged with a client
        $this->syncSubLedgersFromLines($transaction, $lines, $request->date, $request->description);

        return redirect()->route('transactions.show', $transaction)->with('success', 'Transaction posted successfully.');
    }

    /**
     * Before posting: every line with a client and amounts on a sub-ledger GL must have a matching
     * open record (same rules as syncSubLedgersFromLines). Uses full submitted line list so row
     * numbers match the form. $allLines must be 0-indexed in display order.
     */
    private function assertJournalSubLedgerTargetsExist(array $allLines): void
    {
        if ($allLines === []) {
            return;
        }

        $accountIds = array_values(array_unique(array_map(
            'intval',
            array_filter(array_column($allLines, 'account_id'), fn($id) => $id !== null && $id !== '')
        )));
        if ($accountIds === []) {
            return;
        }

        $codeMap = Account::whereIn('id', $accountIds)->pluck('account_code', 'id');

        $savingsByLiability = SavingsProduct::whereIn('savings_liability_account_id', $accountIds)
            ->get()
            ->groupBy('savings_liability_account_id');

        $loanProductsByReceivable = LoanProduct::whereIn('receivable_account_id', $accountIds)
            ->get()
            ->groupBy('receivable_account_id');

        $fdProductsByLiability = FixedDepositProduct::whereIn('deposit_liability_account_id', $accountIds)
            ->get()
            ->groupBy('deposit_liability_account_id');

        $errors = [];

        foreach ($allLines as $idx => $line) {
            $clientId = $line['client_id'] ?? null;
            if (!$clientId) {
                continue;
            }

            $accId  = (int) ($line['account_id'] ?? 0);
            $code   = $codeMap[$accId] ?? null;
            $debit  = (float) ($line['debit'] ?? 0);
            $credit = (float) ($line['credit'] ?? 0);
            if ($debit <= 0 && $credit <= 0) {
                continue;
            }

            $n         = $idx + 1;
            $client    = Client::find($clientId);
            $label     = $client ? "{$client->name} ({$client->client_number})" : "Client #{$clientId}";
            $glAccount = Account::find($accId);
            $acctLabel = $glAccount ? "{$glAccount->account_code} — {$glAccount->account_name}" : "Account #{$accId}";

            // ── Savings liability ───────────────────────────────────────────
            $isSavingsLiability = $savingsByLiability->has($accId)
                || ($code && in_array($code, ['2001', '2005'], true));
            if ($isSavingsLiability) {
                $savingsAccount = null;
                if ($savingsByLiability->has($accId)) {
                    $productIds = $savingsByLiability->get($accId)->pluck('id');
                    $savingsAccount = SavingsAccount::where('client_id', $clientId)
                        ->whereIn('product_id', $productIds)
                        ->where('status', 'active')
                        ->orderBy('id')
                        ->first();
                } else {
                    $savingsAccount = SavingsAccount::where('client_id', $clientId)
                        ->where('status', 'active')
                        ->orderBy('id')
                        ->first();
                }
                if (!$savingsAccount) {
                    $errors[] = "Line {$n}: {$label} has no active savings account for {$acctLabel}. Open a matching savings account or clear the client.";
                }
                continue;
            }

            // ── Fixed deposit liability ─────────────────────────────────────
            if ($fdProductsByLiability->has($accId)) {
                $productIds = $fdProductsByLiability->get($accId)->pluck('id');
                $fd         = FixedDeposit::where('client_id', $clientId)
                    ->whereIn('product_id', $productIds)
                    ->where('status', 'active')
                    ->orderByDesc('id')
                    ->first();
                if (!$fd) {
                    $errors[] = "Line {$n}: {$label} has no active fixed deposit for {$acctLabel}. Create or activate an FD or clear the client.";
                }
                continue;
            }

            // ── Share capital 3001 ──────────────────────────────────────────
            if ($code === '3001') {
                if ($credit > 0) {
                    $share = MemberShare::where('client_id', $clientId)
                        ->whereIn('status', ['unpaid', 'partial'])
                        ->orderBy('id')
                        ->first();
                    if (!$share) {
                        $errors[] = "Line {$n}: {$label} has no unpaid/partial share subscription for {$acctLabel}. Record shares first or clear the client.";
                    }
                } elseif ($debit > 0) {
                    $share = MemberShare::where('client_id', $clientId)
                        ->where('status', '!=', 'liquidated')
                        ->where('amount_paid', '>', 0)
                        ->orderByDesc('id')
                        ->first();
                    if (!$share) {
                        $errors[] = "Line {$n}: {$label} has no share balance to refund against for {$acctLabel}. Clear the client or use a member with share payments.";
                    }
                }
                continue;
            }

            // ── Loan receivable (credit = principal) ────────────────────────
            if ($credit > 0) {
                $isLoanReceivable = $loanProductsByReceivable->has($accId)
                    || ($code && in_array($code, ['1101', '1102', '1103'], true));
                if ($isLoanReceivable) {
                    $loan = null;
                    if ($loanProductsByReceivable->has($accId)) {
                        $pids = $loanProductsByReceivable->get($accId)->pluck('id');
                        $loan = Loan::where('client_id', $clientId)
                            ->whereIn('loan_product_id', $pids)
                            ->whereIn('status', ['active', 'defaulted'])
                            ->orderByDesc('id')
                            ->first();
                    }
                    if (!$loan && $code && in_array($code, ['1101', '1102', '1103'], true)) {
                        $loan = Loan::where('client_id', $clientId)
                            ->whereIn('status', ['active', 'defaulted'])
                            ->orderByDesc('id')
                            ->first();
                    }
                    if (!$loan) {
                        $errors[] = "Line {$n}: {$label} has no active loan for {$acctLabel}. Clear the client or pick a member with an open loan.";
                    }
                }
            }

            // ── Membership fee income ─────────────────────────────────────
            if ($code === '4008' && $credit > 0) {
                if (!$client) {
                    $errors[] = "Line {$n}: Invalid client for membership fee posting.";
                    continue;
                }
                if ((float) $client->membership_fee <= 0) {
                    $errors[] = "Line {$n}: {$label} has no membership fee amount configured on their profile. Set membership fee or clear the client.";
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages([
                'journal_entry' => implode("\n", $errors),
            ]);
        }
    }

    /**
     * Scan journal lines that have a client_id and auto-update the matching sub-ledger
     * from the GL account (product-linked liability/receivable when possible, else chart codes).
     */
    private function syncSubLedgersFromLines(Transaction $transaction, array $lines, string $date, string $description): void
    {
        $accountIds = array_unique(array_column($lines, 'account_id'));
        $codeMap    = Account::whereIn('id', $accountIds)->pluck('account_code', 'id');

        $savingsByLiability = SavingsProduct::whereIn('savings_liability_account_id', $accountIds)
            ->get()
            ->groupBy('savings_liability_account_id');

        $loanProductsByReceivable = LoanProduct::whereIn('receivable_account_id', $accountIds)
            ->get()
            ->groupBy('receivable_account_id');

        $fdProductsByLiability = FixedDepositProduct::whereIn('deposit_liability_account_id', $accountIds)
            ->get()
            ->groupBy('deposit_liability_account_id');

        foreach ($lines as $line) {
            $clientId = $line['client_id'] ?? null;
            if (!$clientId) continue;

            $accId       = (int) $line['account_id'];
            $code        = $codeMap[$accId] ?? null;
            $debit       = (float)($line['debit']  ?? 0);
            $credit      = (float)($line['credit'] ?? 0);
            $lineDesc    = trim((string) ($line['description'] ?? '')) ?: $description;
            if ($debit <= 0 && $credit <= 0) continue;

            // ── Savings liability (product-linked or legacy 2001 / 2005) ─────
            $savingsAccount = null;
            if ($savingsByLiability->has($accId)) {
                $productIds = $savingsByLiability->get($accId)->pluck('id');
                $savingsAccount = SavingsAccount::where('client_id', $clientId)
                    ->whereIn('product_id', $productIds)
                    ->where('status', 'active')
                    ->orderBy('id')
                    ->first();
            } elseif ($code && in_array($code, ['2001', '2005'], true)) {
                $savingsAccount = SavingsAccount::where('client_id', $clientId)
                    ->where('status', 'active')
                    ->orderBy('id')
                    ->first();
            }

            if ($savingsAccount) {
                $type   = $credit > 0 ? 'deposit' : 'withdrawal';
                $amount = $credit > 0 ? $credit : $debit;

                // balance_before/after get corrected by recalculateLedger() below if this
                // journal's date isn't chronologically last for the account -- these are
                // just its as-entered values.
                $balBefore = $savingsAccount->balance;
                $balAfter  = $type === 'deposit' ? $balBefore + $amount : max(0, $balBefore - $amount);

                SavingsTransaction::create([
                    'savings_account_id' => $savingsAccount->id,
                    'transaction_type'   => $type,
                    'amount'             => $amount,
                    'balance_before'     => $balBefore,
                    'balance_after'      => $balAfter,
                    'transaction_date'   => $date,
                    'reference'          => $transaction->reference,
                    'description'        => $lineDesc,
                    'transaction_id'     => $transaction->id,
                    'created_by'         => auth()->id(),
                ]);

                $this->savingsService->recalculateLedger($savingsAccount);
                continue;
            }

            // ── Fixed deposit principal (FD product liability account) ────────
            if ($fdProductsByLiability->has($accId)) {
                $productIds = $fdProductsByLiability->get($accId)->pluck('id');
                $fd         = FixedDeposit::where('client_id', $clientId)
                    ->whereIn('product_id', $productIds)
                    ->where('status', 'active')
                    ->orderByDesc('id')
                    ->first();
                if ($fd) {
                    if ($credit > 0) {
                        $fd->increment('principal', $credit);
                    } elseif ($debit > 0) {
                        $fd->update(['principal' => max(0, $fd->principal - $debit)]);
                    }
                }
                continue;
            }

            // ── Share Capital ─────────────────────────────────────────────────
            if ($code === '3001') {
                if ($credit > 0) {
                    $share = MemberShare::where('client_id', $clientId)
                        ->whereIn('status', ['unpaid', 'partial'])
                        ->orderBy('id')
                        ->first();
                } else {
                    $share = MemberShare::where('client_id', $clientId)
                        ->where('status', '!=', 'liquidated')
                        ->where('amount_paid', '>', 0)
                        ->orderByDesc('id')
                        ->first();
                }
                if ($share) {
                    $amount = $credit > 0 ? $credit : $debit;
                    $type   = $credit > 0 ? 'payment' : 'refund';

                    $newPaid   = $credit > 0
                        ? min($share->share_value, $share->amount_paid + $amount)
                        : max(0, $share->amount_paid - $amount);
                    $newStatus = $newPaid >= $share->share_value ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid');

                    $share->update(['amount_paid' => $newPaid, 'status' => $newStatus]);

                    \App\Models\ShareTransaction::create([
                        'share_id'                 => $share->id,
                        'client_id'                => $clientId,
                        'type'                     => $type,
                        'amount'                   => $amount,
                        'transaction_date'         => $date,
                        'reference'                => $transaction->reference,
                        'notes'                    => $lineDesc,
                        'journal_transaction_id'   => $transaction->id,
                        'created_by'               => auth()->id(),
                    ]);
                }
                continue;
            }

            // ── Loan receivable (product-linked or legacy 1101–1103; credit = principal) ──
            if ($credit > 0) {
                $loan = null;
                if ($loanProductsByReceivable->has($accId)) {
                    $pids = $loanProductsByReceivable->get($accId)->pluck('id');
                    $loan = Loan::where('client_id', $clientId)
                        ->whereIn('loan_product_id', $pids)
                        ->whereIn('status', ['active', 'defaulted'])
                        ->orderByDesc('id')
                        ->first();
                }
                if (!$loan && $code && in_array($code, ['1101', '1102', '1103'], true)) {
                    $loan = Loan::where('client_id', $clientId)
                        ->whereIn('status', ['active', 'defaulted'])
                        ->orderByDesc('id')
                        ->first();
                }
                if ($loan) {
                    $newPrincipal = max(0, $loan->outstanding_principal - $credit);
                    $status       = $newPrincipal <= 0 && $loan->outstanding_interest <= 0 ? 'closed' : $loan->status;
                    $loan->update(['outstanding_principal' => $newPrincipal, 'status' => $status]);
                }
            }

            // ── Membership fee income ─────────────────────────────────────────
            if ($code === '4008' && $credit > 0) {
                $client = Client::find($clientId);
                if ($client) {
                    $newPaid   = min($client->membership_fee, $client->membership_fee_paid + $credit);
                    $newStatus = $newPaid >= $client->membership_fee ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid');
                    $client->update(['membership_fee_paid' => $newPaid, 'membership_fee_status' => $newStatus]);
                }
            }
        }
    }

    public function show(Transaction $transaction)
    {
        $transaction->load('lines.account', 'createdBy', 'originalTransaction', 'reversalTransaction');
        $editBlockReason = $this->editBlockReason($transaction);
        $linkedClientId  = $this->resolveTransactionClientId($transaction) ?? $transaction->lines->pluck('client_id')->filter()->first();
        $linkedClient    = $linkedClientId ? Client::find($linkedClientId) : null;

        // Group deposits/withdrawals are blocked from the generic line editor
        // (editing GL lines alone wouldn't touch the member's balance), but an
        // individual-mode posting maps 1:1 to a single GroupTransaction row and
        // can be corrected in place via its own small form instead.
        $editableGroupTransaction = null;
        if ($transaction->module === 'groups') {
            $groupTxns = \App\Models\GroupTransaction::where('journal_transaction_id', $transaction->id)->get();
            if ($groupTxns->count() === 1 && $groupTxns->first()->posting_type === 'individual') {
                $editableGroupTransaction = $groupTxns->first();
            }
        }

        // Segment each line counts under (member → line tag → account default)
        $lineRows = $transaction->lines->map(fn ($l) => (object) ['account_id' => $l->account_id, 'client_id' => $l->client_id, 'segment_id' => $l->segment_id,
            'transaction_id' => $transaction->id, 'module' => $transaction->module, 'module_id' => $transaction->module_id]);
        $lineSegments = collect($this->accountingService->segmentsForLines($lineRows))->values()->all();
        $segmentNames = \App\Models\ClientSegment::orderBy('name')->pluck('name', 'id');

        return view('transactions.show', compact('transaction', 'editBlockReason', 'linkedClient', 'editableGroupTransaction', 'lineSegments', 'segmentNames'));
    }

    public function edit(Transaction $transaction)
    {
        if ($transaction->isReversed() || $transaction->isReversal()) {
            return back()->with('error', 'Reversed transactions cannot be edited.');
        }
        if ($reason = $this->editBlockReason($transaction)) {
            return back()->with('error', $reason);
        }

        $transaction->load('lines.account');
        $accounts = Account::where('is_active', true)->orderBy('account_code')->get();
        $clients  = Client::orderBy('name')->get(['id', 'client_number', 'name']);
        $segments = \App\Models\ClientSegment::where('is_active', true)->orderBy('name')->get();

        $inferredClientIds = $this->inferLineClientIds($transaction);

        $lineRows = $transaction->lines->map(fn($l) => [
            'account_id'  => $l->account_id,
            'client_id'   => $inferredClientIds[$l->id] ?? $l->client_id,
            'segment_id'  => $l->segment_id,
            'description' => $l->description,
            'debit'       => $l->debit,
            'credit'      => $l->credit,
        ])->values()->toArray();

        return view('transactions.edit', compact('transaction', 'accounts', 'clients', 'segments', 'lineRows'));
    }

    /**
     * Module-generated transactions (savings/loan/FD/shares/membership fee) never set
     * transaction_lines.client_id at creation — the link is implicit via module_id.
     * Resolve it so the edit form doesn't present an already-linked transaction as unlinked.
     */
    private function resolveTransactionClientId(Transaction $transaction): ?int
    {
        return match ($transaction->module) {
            'savings'       => SavingsAccount::find($transaction->module_id)?->client_id,
            'loan'          => Loan::find($transaction->module_id)?->client_id,
            'fixed_deposit' => FixedDeposit::withTrashed()->find($transaction->module_id)?->client_id,
            'member_share'  => MemberShare::find($transaction->module_id)?->client_id,
            'client'        => $transaction->module_id,
            default         => null,
        };
    }

    /**
     * For each line, keep its own client_id if already set (manual entries tag this
     * explicitly, possibly per-client on multi-client journals); otherwise, only fill in
     * the resolved transaction client on lines that actually hit a client sub-ledger
     * account (savings liability, loan receivable, FD liability, share capital,
     * membership fee income) — not the cash/contra leg — mirroring the same detection
     * syncSubLedgersFromLines() uses on save.
     *
     * @return array<int, int|null> line id => client id
     */
    private function inferLineClientIds(Transaction $transaction): array
    {
        $resolvedClientId = $this->resolveTransactionClientId($transaction);
        if (!$resolvedClientId) {
            return $transaction->lines->pluck('client_id', 'id')->all();
        }

        $accountIds = $transaction->lines->pluck('account_id')->unique()->values();
        $codeMap    = Account::whereIn('id', $accountIds)->pluck('account_code', 'id');

        $savingsLiabilityIds = SavingsProduct::whereIn('savings_liability_account_id', $accountIds)
            ->pluck('savings_liability_account_id')->all();
        $loanReceivableIds = LoanProduct::whereIn('receivable_account_id', $accountIds)
            ->pluck('receivable_account_id')->all();
        $fdLiabilityIds = FixedDepositProduct::whereIn('deposit_liability_account_id', $accountIds)
            ->pluck('deposit_liability_account_id')->all();

        $result = [];
        foreach ($transaction->lines as $line) {
            if ($line->client_id) {
                $result[$line->id] = $line->client_id;
                continue;
            }

            $code = $codeMap[$line->account_id] ?? null;
            $isSubLedgerLine = in_array($line->account_id, $savingsLiabilityIds, true)
                || in_array($line->account_id, $loanReceivableIds, true)
                || in_array($line->account_id, $fdLiabilityIds, true)
                || in_array($code, ['2001', '2005', '1101', '1102', '1103', '3001', '4008'], true);

            $result[$line->id] = $isSubLedgerLine ? $resolvedClientId : null;
        }

        return $result;
    }

    public function update(Request $request, Transaction $transaction)
    {
        if ($transaction->isReversed() || $transaction->isReversal()) {
            return back()->with('error', 'Reversed transactions cannot be edited.');
        }
        if ($reason = $this->editBlockReason($transaction)) {
            return back()->with('error', $reason);
        }

        $request->validate([
            'date'               => ['required', 'date', 'before_or_equal:today', new \App\Rules\DateInOpenPeriod()],
            'description'        => 'required|string|max:500',
            'reference'          => 'required|string|max:100|unique:transactions,reference,' . $transaction->id,
            'lines'              => 'required|array|min:2',
            'lines.*.account_id' => 'required|exists:accounts,id',
            'lines.*.client_id'  => 'nullable|exists:clients,id',
            'lines.*.segment_id' => 'nullable|exists:client_segments,id',
            'lines.*.debit'      => 'required|numeric|min:0',
            'lines.*.credit'     => 'required|numeric|min:0',
        ]);

        $allLines = array_values($request->lines);
        $this->assertJournalSubLedgerTargetsExist($allLines);

        $lines = array_values(array_filter($request->lines, fn($l) => ($l['debit'] + $l['credit']) > 0));

        $totalDebit  = array_sum(array_column($lines, 'debit'));
        $totalCredit = array_sum(array_column($lines, 'credit'));
        if (abs($totalDebit - $totalCredit) >= 0.01) {
            return back()->withInput()->with('error', 'Transaction is not balanced. Debits must equal credits.');
        }

        $transaction->load('lines');
        $this->assertSubLedgerReversible($transaction, false);

        \DB::transaction(function () use ($transaction, $request, $lines) {
            // Reverse whatever sub-ledger impacts the original entry had — the same
            // per-module dispatcher used by Reverse/Delete, so savings balances, share
            // records, loan principal, etc. unwind correctly regardless of module.
            $this->reverseModuleImpact($transaction);

            // Delete old lines
            $transaction->lines()->delete();

            // Update header
            $transaction->update([
                'date'        => $request->date,
                'description' => $request->description,
                'reference'   => $request->reference,
            ]);

            // Insert new lines
            foreach ($lines as $line) {
                $transaction->lines()->create([
                    'account_id'  => $line['account_id'],
                    'client_id'   => $line['client_id'] ?: null,
                    'segment_id'  => $line['segment_id'] ?: null,
                    'description' => $line['description'] ?? null,
                    'debit'       => $line['debit'],
                    'credit'      => $line['credit'],
                ]);
            }

            // Re-apply sub-ledger impacts from the new values
            $this->syncSubLedgersFromLines($transaction, $lines, $request->date, $request->description);
        });

        return redirect()->route('transactions.show', $transaction)->with('success', 'Transaction updated successfully.');
    }

    /**
     * Some transactions carry side effects that can't be safely regenerated from
     * edited GL lines alone (loan schedules, payroll runs, FD lifecycle state).
     * Those must go through Reverse + re-post via the proper module screen instead.
     */
    private function editBlockReason(Transaction $transaction): ?string
    {
        $desc = strtolower($transaction->description ?? '');

        return match (true) {
            $transaction->module === 'fixed_deposit' =>
                'Fixed deposit transactions affect maturity and interest calculations and cannot be edited directly. Reverse this entry and re-post the correct fixed deposit action instead.',
            $transaction->module === 'payroll' =>
                'Payroll transactions cannot be edited directly. Reverse this entry (it resets the payroll run to draft) and reprocess payroll instead.',
            $transaction->module === 'groups' =>
                'Group transactions cannot be edited directly. Reverse this entry and re-post the correct group transaction instead.',
            $transaction->module === 'loan' && str_contains($desc, 'loan disbursement') =>
                'Loan disbursement entries generate the repayment schedule and cannot be edited directly. Reverse this entry and re-disburse the loan with the correct values.',
            $transaction->module === 'loan' && str_contains($desc, 'loan repayment') =>
                'Loan repayment entries affect the repayment schedule allocation and cannot be edited directly. Reverse this entry and re-post the correct repayment.',
            $transaction->module === 'member_share' && (str_contains($desc, 'revalu') || str_contains($desc, 'liquidat')) =>
                'Share revaluation/liquidation entries cannot be edited directly. Reverse this entry and re-post the correct action.',
            default => null,
        };
    }

    public function reverse(Request $request, Transaction $transaction)
    {
        if ($transaction->isReversed()) {
            return back()->with('error', 'This transaction has already been reversed.');
        }

        if ($transaction->isReversal()) {
            return back()->with('error', 'A reversal transaction cannot itself be reversed.');
        }

        $request->validate([
            'reversal_reason' => 'required|string|max:255',
            'reversal_date'   => ['required', 'date', 'before_or_equal:today', new \App\Rules\DateInOpenPeriod()],
        ]);

        $transaction->load('lines');
        $this->assertSubLedgerReversible($transaction, false);

        $reversalLines = $transaction->lines->map(fn($l) => [
            'account_id'  => $l->account_id,
            // keep the member / segment so the reversal counts under the same segment as the original
            'client_id'   => $l->client_id,
            'segment_id'  => $l->segment_id,
            'debit'       => $l->credit,
            'credit'      => $l->debit,
            'description' => 'Reversal: ' . $l->description,
        ])->toArray();

        $reversal = $this->accountingService->post(
            $request->reversal_date,
            'REVERSAL of ' . $transaction->reference . ': ' . $request->reversal_reason,
            $reversalLines,
            'reversal',
            $transaction->id
        );

        $reversal->update(['reversal_of' => $transaction->id, 'reversal_reason' => $request->reversal_reason]);
        $transaction->update(['reversed_by' => $reversal->id]);

        $this->reverseModuleImpact($transaction);

        return redirect()->route('transactions.show', $reversal)
            ->with('success', 'Transaction reversed successfully. Reversal entry: ' . $reversal->reference);
    }

    public function destroy(Transaction $transaction)
    {
        $ref = $transaction->reference;

        $transaction->load('lines');
        $this->assertSubLedgerReversible($transaction, true);

        $this->reverseModuleImpact($transaction);

        $transaction->lines()->delete();
        $transaction->delete();

        return redirect()->route('transactions.index')
            ->with('success', "Transaction {$ref} has been permanently deleted.");
    }

    // ── Unified module impact dispatcher ─────────────────────────────────────

    private function reverseModuleImpact(Transaction $transaction): void
    {
        $transaction->loadMissing('lines');

        match ($transaction->module) {
            'client'        => $this->reverseMembershipFeeImpact($transaction),
            'loan'          => $this->reverseLoanImpact($transaction),
            'savings'       => $this->reverseSavingsImpact($transaction),
            'payroll'       => $this->reversePayrollImpact($transaction),
            'member_share'  => $this->reverseMemberShareImpact($transaction),
            'fixed_deposit' => $this->reverseFixedDepositImpact($transaction),
            'groups'        => $this->reverseGroupTransactionImpact($transaction),
            'manual'        => $this->reverseManualSubLedgers($transaction),
            'loan_provision' => $this->reverseLoanProvisionImpact($transaction),
            'loan_correction' => $this->reverseLoanCorrectionImpact($transaction),
            'loan_transfer' => $this->reverseLoanTransferImpact($transaction),
            'loan_activation' => $this->reverseLoanActivationImpact($transaction),
            'loan_lockup' => $this->reverseLoanLockupImpact($transaction),
            'loan_topup' => $this->reverseLoanTopUpImpact($transaction),
            'overdraft_charge' => $this->reverseOverdraftChargeImpact($transaction),
            'overdraft_fee' => $this->reverseOverdraftFeeImpact($transaction),
            'member_closure' => $this->reverseMemberClosureImpact($transaction),
            'loan_writeoff' => $this->reverseLoanWriteOffImpact($transaction),
            'loan_writeoff_recovery' => $this->reverseBadDebtRecoveryImpact($transaction),
            default         => null,
        };
    }

    /** Bad debt recovery journals: remove the member's savings statement line (if paid from savings) and the recovery. */
    private function reverseBadDebtRecoveryImpact(Transaction $transaction): void
    {
        $this->reverseSavingsImpact($transaction);
        if ($rec = \App\Models\LoanWriteOffRecovery::find($transaction->module_id)) {
            app(\App\Services\LoanWriteOffService::class)->undoRecovery($rec, false);
        }
    }

    /** Loan write-off journals: put the loan back in Locked-Up Loans with its balances (checked beforehand). */
    private function reverseLoanWriteOffImpact(Transaction $transaction): void
    {
        $wo = \App\Models\LoanWriteOff::find($transaction->module_id);
        if ($wo && $wo->status === 'applied') {
            app(\App\Services\LoanWriteOffService::class)->undo($wo, false);
        }
    }

    /** Account closure journals: reopen the member and the savings accounts, restore the balances. */
    private function reverseMemberClosureImpact(Transaction $transaction): void
    {
        $closure = \App\Models\MemberClosure::find($transaction->module_id);
        if ($closure && $closure->status === 'applied') {
            app(\App\Services\MemberClosureService::class)->reopen($closure, false);
        }
    }

    /** Overdraft charge journals: remove the statement line (ledger rebuilt) and the charge record (checked beforehand). */
    private function reverseOverdraftChargeImpact(Transaction $transaction): void
    {
        $this->reverseSavingsImpact($transaction);
        if ($charge = \App\Models\OverdraftCharge::find($transaction->module_id)) {
            if ($run = $charge->run) {   // keep the month-end run's totals right
                $run->update(['accounts' => max(0, $run->accounts - 1), 'total' => round(max(0, $run->total - $charge->amount), 2)]);
            }
            $charge->delete();
        }
    }

    /** Overdraft fee income journals: give the amounts back to the accrued charges. */
    private function reverseOverdraftFeeImpact(Transaction $transaction): void
    {
        if ($rec = \App\Models\OverdraftFeeRecognition::find($transaction->module_id)) {
            app(\App\Services\OverdraftService::class)->unrecognise($rec, false);
        }
    }

    /** Loan top-up journals: restore the loan (and savings, when paid there) as before the top-up (checked beforehand). */
    private function reverseLoanTopUpImpact(Transaction $transaction): void
    {
        $topUp = \App\Models\LoanTopUp::find($transaction->module_id);
        if ($topUp && $topUp->status === 'applied') {
            app(\App\Services\LoanTopUpService::class)->undo($topUp, false, (int) $transaction->id);
        }
    }

    /** Loan lock-up journals: restore the loan as it was before the lock-up (checked beforehand). */
    private function reverseLoanLockupImpact(Transaction $transaction): void
    {
        $lockup = \App\Models\LoanLockup::find($transaction->module_id);
        if ($lockup && $lockup->status === 'executed') {
            app(\App\Services\LoanLockupService::class)->undo($lockup, false);
        }
    }

    /** Locked-Up → active journals: return the loan to Locked-Up Loans (checked beforehand). */
    private function reverseLoanActivationImpact(Transaction $transaction): void
    {
        $activation = \App\Models\LoanActivation::find($transaction->module_id);
        if ($activation && $activation->status === 'applied') {
            app(\App\Services\LockedUpActivationService::class)->undo($activation, false);
        }
    }

    /** Locked-Up loan transfer (import) journals: remove the transferred loan (no recoveries — checked beforehand). */
    private function reverseLoanTransferImpact(Transaction $transaction): void
    {
        Loan::where('id', $transaction->module_id)->first()?->delete();
    }

    /**
     * Loan provision journals: mark the provision run as reversed so it no longer
     * counts as the latest posted run (the GL movement is unwound by the reversal itself).
     */
    /** Loan balance correction journals: restore the loan + schedule from the correction's snapshot. */
    private function reverseLoanCorrectionImpact(Transaction $transaction): void
    {
        $correction = \App\Models\LoanCorrection::find($transaction->module_id);
        if ($correction && $correction->status === 'applied') {
            app(\App\Services\LoanCorrectionService::class)->undo($correction, false);
        }
    }

    private function reverseLoanProvisionImpact(Transaction $transaction): void
    {
        \App\Models\LoanProvision::where('id', $transaction->module_id)
            ->update(['status' => 'reversed']);
    }

    /**
     * Block reversal/delete when sub-ledgers cannot be safely unwound (e.g. disbursement after repayments).
     */
    private function assertSubLedgerReversible(Transaction $transaction, bool $isDestroy): void
    {
        $desc = strtolower($transaction->description ?? '');

        // A savings withdrawal that paid a loan repayment is removed together with that repayment, from the repayment's journal
        if ($transaction->module === 'savings') {
            $links = app(\App\Services\LoanRecoveryLinkService::class);
            foreach (SavingsTransaction::where('transaction_id', $transaction->id)->get() as $st) {
                if (($rep = $links->repaymentFor($st)) && $rep->transaction_id) {
                    $repTx = Transaction::find($rep->transaction_id);
                    $msg = "This withdrawal paid a loan repayment of " . number_format((float) $rep->amount, 2) . " on " . $rep->payment_date->format('d M Y')
                        . ". Delete or reverse the loan repayment journal " . ($repTx->reference ?? '') . " instead — this withdrawal is removed with it.";
                    if ($isDestroy) {
                        throw new HttpResponseException(redirect()->route('transactions.index')->with('error', $msg));
                    }
                    throw ValidationException::withMessages(['reversal_reason' => $msg]);
                }
            }
        }

        // Savings interest runs are undone as a whole (journal + every member's statement row) from Running Interest
        if ($transaction->module === 'savings_interest') {
            $msg = 'This is a savings interest run. Undo it from Accounting → Running Interest — that deletes the journal and every member\'s interest row together.';
            if ($isDestroy) {
                throw new HttpResponseException(redirect()->route('transactions.index')->with('error', $msg));
            }
            throw ValidationException::withMessages(['reversal_reason' => $msg]);
        }

        if ($transaction->module === 'loan_correction') {
            $correction = \App\Models\LoanCorrection::find($transaction->module_id);
            if ($correction && $correction->status === 'applied') {
                try {
                    app(\App\Services\LoanCorrectionService::class)->assertUndoable($correction);
                } catch (ValidationException $e) {
                    $msg = collect($e->errors())->flatten()->first();
                    if ($isDestroy) {
                        throw new HttpResponseException(redirect()->route('transactions.index')->with('error', $msg));
                    }
                    throw ValidationException::withMessages(['reversal_reason' => $msg]);
                }
            }
        }

        if ($transaction->module === 'loan_writeoff') {
            $wo = \App\Models\LoanWriteOff::find($transaction->module_id);
            if ($wo && $wo->status === 'applied') {
                try {
                    app(\App\Services\LoanWriteOffService::class)->assertUndoable($wo);
                } catch (ValidationException $e) {
                    $msg = collect($e->errors())->flatten()->first();
                    if ($isDestroy) {
                        throw new HttpResponseException(redirect()->route('transactions.index')->with('error', $msg));
                    }
                    throw ValidationException::withMessages(['reversal_reason' => $msg]);
                }
            }
        }

        if ($transaction->module === 'loan_lockup') {
            $lockup = \App\Models\LoanLockup::find($transaction->module_id);
            if ($lockup && $lockup->status === 'executed') {
                try {
                    app(\App\Services\LoanLockupService::class)->assertUndoable($lockup);
                } catch (ValidationException $e) {
                    $msg = collect($e->errors())->flatten()->first();
                    if ($isDestroy) {
                        throw new HttpResponseException(redirect()->route('transactions.index')->with('error', $msg));
                    }
                    throw ValidationException::withMessages(['reversal_reason' => $msg]);
                }
            }
        }

        if ($transaction->module === 'loan_activation') {
            $activation = \App\Models\LoanActivation::find($transaction->module_id);
            if ($activation && $activation->status === 'applied') {
                try {
                    app(\App\Services\LockedUpActivationService::class)->assertUndoable($activation);
                } catch (ValidationException $e) {
                    $msg = collect($e->errors())->flatten()->first();
                    if ($isDestroy) {
                        throw new HttpResponseException(redirect()->route('transactions.index')->with('error', $msg));
                    }
                    throw ValidationException::withMessages(['reversal_reason' => $msg]);
                }
            }
        }

        if ($transaction->module === 'overdraft_charge' && ($charge = \App\Models\OverdraftCharge::find($transaction->module_id))) {
            try {
                app(\App\Services\OverdraftService::class)->assertChargeReversible($charge);
            } catch (\InvalidArgumentException $e) {
                if ($isDestroy) {
                    throw new HttpResponseException(redirect()->route('transactions.index')->with('error', $e->getMessage()));
                }
                throw ValidationException::withMessages(['reversal_reason' => $e->getMessage()]);
            }
        }

        if ($transaction->module === 'loan_topup') {
            $topUp = \App\Models\LoanTopUp::find($transaction->module_id);
            if ($topUp && $topUp->status === 'applied') {
                try {
                    app(\App\Services\LoanTopUpService::class)->assertUndoable($topUp);
                } catch (ValidationException $e) {
                    $msg = collect($e->errors())->flatten()->first();
                    if ($isDestroy) {
                        throw new HttpResponseException(redirect()->route('transactions.index')->with('error', $msg));
                    }
                    throw ValidationException::withMessages(['reversal_reason' => $msg]);
                }
            }
        }

        if ($transaction->module === 'loan_transfer' && LoanRepayment::where('loan_id', $transaction->module_id)->exists()) {
            $msg = 'Cannot reverse this loan transfer because the loan has recoveries. Reverse those first.';
            if ($isDestroy) {
                throw new HttpResponseException(redirect()->route('transactions.index')->with('error', $msg));
            }
            throw ValidationException::withMessages(['reversal_reason' => $msg]);
        }

        if ($transaction->module === 'loan' && str_contains($desc, 'loan disbursement')) {
            $loan = Loan::find($transaction->module_id);
            if ($loan && LoanRepayment::where('loan_id', $loan->id)->exists()) {
                $msg = 'Cannot reverse this loan disbursement because repayments exist. Reverse those repayment journals first, or use a corrective journal entry.';
                if ($isDestroy) {
                    throw new HttpResponseException(
                        redirect()->route('transactions.index')->with('error', $msg)
                    );
                }
                throw ValidationException::withMessages(['reversal_reason' => $msg]);
            }
        }
    }

    /**
     * Loan journals: savings-linked rows (fees from savings), repayments, or disbursement unwind.
     */
    private function reverseLoanImpact(Transaction $transaction): void
    {
        $desc = strtolower($transaction->description ?? '');

        $this->reverseSavingsImpact($transaction);

        if (str_contains($desc, 'loan repayment')) {
            $this->reverseLoanRepaymentImpact($transaction);

            return;
        }

        if (str_contains($desc, 'loan disbursement')) {
            $this->reverseLoanDisbursementImpact($transaction);
        }
    }

    private function reverseLoanDisbursementImpact(Transaction $transaction): void
    {
        $loan = Loan::find($transaction->module_id);
        if (!$loan) {
            return;
        }

        $loan->schedules()->delete();
        $loan->update([
            'status'                => 'pending',
            'disbursement_date'     => null,
            'maturity_date'         => null,
            'outstanding_principal' => 0,
            'outstanding_interest'  => 0,
            'outstanding_penalty'   => 0,
        ]);
    }

    /**
     * Share module journals: savings leg + share_transactions / member_shares state.
     */
    private function reverseMemberShareImpact(Transaction $transaction): void
    {
        $this->reverseSavingsImpact($transaction);

        $rows = ShareTransaction::where('journal_transaction_id', $transaction->id)->get();

        foreach ($rows as $st) {
            $share = MemberShare::find($st->share_id);
            if (!$share) {
                $st->delete();
                continue;
            }

            match ($st->type) {
                'payment'     => $this->reverseSharePaymentLedger($share, $st),
                'revaluation' => $this->reverseShareRevaluationLedger($share, $st),
                'liquidation' => $this->reverseShareLiquidationLedger($share, $st),
                default       => null,
            };

            $st->delete();
        }
    }

    private function reverseSharePaymentLedger(MemberShare $share, ShareTransaction $st): void
    {
        $newPaid   = max(0, $share->amount_paid - $st->amount);
        $newStatus = $newPaid >= $share->share_value ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid');
        $share->update(['amount_paid' => $newPaid, 'status' => $newStatus]);
    }

    private function reverseShareRevaluationLedger(MemberShare $share, ShareTransaction $st): void
    {
        if ($st->old_value === null) {
            return;
        }

        $restoredPaid = $st->amount_paid_before !== null
            ? (float) $st->amount_paid_before
            : min((float) $share->amount_paid, (float) $st->old_value);
        $newStatus = $restoredPaid >= (float) $st->old_value ? 'paid' : ($restoredPaid > 0 ? 'partial' : 'unpaid');
        $share->update([
            'share_value' => $st->old_value,
            'amount_paid' => $restoredPaid,
            'status'      => $newStatus,
        ]);
    }

    private function reverseShareLiquidationLedger(MemberShare $share, ShareTransaction $st): void
    {
        $paid = (float) $share->amount_paid;
        $val  = (float) $share->share_value;
        $share->update([
            'status'            => $paid >= $val ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'),
            'liquidated_at'     => null,
            'liquidation_notes' => null,
            'liquidated_by'     => null,
        ]);
    }

    /**
     * Payroll journal: reverse salary deposits on member savings (via transaction_id) and set run back to draft.
     */
    private function reversePayrollImpact(Transaction $transaction): void
    {
        $this->reverseSavingsImpact($transaction);

        $run = PayrollRun::find($transaction->module_id);
        if ($run && $run->status === 'processed') {
            $run->update([
                'status'       => 'draft',
                'processed_by' => null,
                'processed_at' => null,
            ]);
        }
    }

    // ── Client — membership fee ───────────────────────────────────────────────

    private function reverseMembershipFeeImpact(Transaction $transaction): void
    {
        if (!str_contains($transaction->description, 'Membership fee')) return;

        $client = Client::find($transaction->module_id);
        if (!$client) return;

        $membershipIncomeId = Account::where('account_code', '4008')->value('id');
        $amount = $transaction->lines->where('account_id', $membershipIncomeId)->sum('credit');
        if ($amount <= 0) return;

        $newPaid   = max(0, $client->membership_fee_paid - $amount);
        $newStatus = $newPaid <= 0 ? 'unpaid' : ($newPaid >= $client->membership_fee ? 'paid' : 'partial');
        $client->update(['membership_fee_paid' => $newPaid, 'membership_fee_status' => $newStatus]);

        SavingsTransaction::where('transaction_id', $transaction->id)->each(function ($st) {
            $account = $st->savingsAccount;
            $st->delete();
            if ($account) {
                $this->savingsService->recalculateLedger($account);
            }
        });
    }

    // ── Loan — repayment ─────────────────────────────────────────────────────

    private function reverseLoanRepaymentImpact(Transaction $transaction): void
    {
        if (!str_contains($transaction->description, 'Loan repayment')) return;

        $repayment = LoanRepayment::where('transaction_id', $transaction->id)->first();
        if (!$repayment) return;

        $loan = Loan::find($transaction->module_id);
        if (!$loan) return;

        // Paid from savings: the withdrawal that funded it goes too, or the money leaves the member's savings for nothing
        $links = app(\App\Services\LoanRecoveryLinkService::class);
        $funding = $links->fundingWithdrawal($repayment);

        $loan->update([
            'outstanding_principal' => $loan->outstanding_principal + $repayment->principal_paid,
            'outstanding_interest'  => $loan->outstanding_interest  + $repayment->interest_paid,
            'outstanding_penalty'   => $loan->outstanding_penalty   + $repayment->penalty_paid,
            'penalty_brought_forward' => round((float) $loan->penalty_brought_forward + (float) $repayment->penalty_bf_paid, 2),
            'status'                => $loan->status === 'closed' && ($repayment->principal_paid + $repayment->interest_paid) > 0.005
                ? ($loan->isLockedUp() ? 'defaulted' : 'active') : $loan->status,
        ]);

        $remainingPrincipal = $repayment->principal_paid;
        $remainingInterest  = $repayment->interest_paid;

        // Penalty it paid on charged installments is owed again (the charges themselves stay — the installment was late)
        $penaltyBack = round((float) $repayment->penalty_paid - (float) $repayment->penalty_bf_paid, 2);
        foreach ($loan->schedules()->where('penalty_paid', '>', 0)->orderByDesc('installment_no')->get() as $s) {
            if ($penaltyBack <= 0) {
                break;
            }
            $back = round(min($penaltyBack, (float) $s->penalty_paid), 2);
            $s->update(['penalty_paid' => round((float) $s->penalty_paid - $back, 2)]);
            $penaltyBack = round($penaltyBack - $back, 2);
        }

        // Unwind from any installment carrying payments, whatever its status: a part-paid
        // installment that has since fallen due is relabelled "overdue" but still holds the money.
        $loan->schedules()
            ->where(fn ($q) => $q->where('principal_paid', '>', 0)->orWhere('interest_paid', '>', 0))
            ->orderByDesc('installment_no')
            ->each(function ($schedule) use (&$remainingPrincipal, &$remainingInterest) {
                if ($remainingPrincipal <= 0 && $remainingInterest <= 0) return false;

                $pRemove = min($remainingPrincipal, $schedule->principal_paid);
                $iRemove = min($remainingInterest,  $schedule->interest_paid);
                $schedule->principal_paid -= $pRemove;
                $schedule->interest_paid  -= $iRemove;
                $remainingPrincipal       -= $pRemove;
                $remainingInterest        -= $iRemove;

                $schedule->status = ($schedule->principal_paid <= 0.001 && $schedule->interest_paid <= 0.001)
                    ? ($schedule->due_date < now()->toDateString() ? 'overdue' : 'pending')
                    : 'partial';
                $schedule->save();
            });

        // Day-based loans: interest the repayment paid beyond its installments was carried
        // interest — give it back, then re-project the installments not yet charged.
        if ($loan->isDayBasedInterest()) {
            if ($remainingInterest > 0.005) {
                $loan->update(['interest_carried' => round((float) $loan->interest_carried + $remainingInterest, 2)]);
            }
            app(\App\Services\LoanInterestService::class)->rebalance($loan->fresh());
        }

        $repayment->delete();

        if ($funding) {
            $links->removeWithdrawal($funding, "its repayment on {$loan->loan_number} (journal {$transaction->reference}) was removed");
        }
    }

    // ── Savings — deposit / withdrawal / transfer ─────────────────────────────

    private function reverseSavingsImpact(Transaction $transaction): void
    {
        // Find all savings transactions linked to this journal entry
        $savingsTxns = SavingsTransaction::where('transaction_id', $transaction->id)->get();

        foreach ($savingsTxns as $st) {
            $account = SavingsAccount::find($st->savings_account_id);
            if (!$account) { $st->delete(); continue; }

            // If this was an interest posting, roll back last_interest_date so
            // the same period can be re-posted after deletion/reversal.
            if (str_contains(strtolower($st->description ?? ''), 'interest credit')) {
                $prevInterest = SavingsTransaction::where('savings_account_id', $account->id)
                    ->where('id', '<', $st->id)
                    ->where('description', 'like', '%Interest credit%')
                    ->orderByDesc('transaction_date')
                    ->orderByDesc('id')
                    ->value('transaction_date');
                $account->update(['last_interest_date' => $prevInterest]);
            }

            $st->delete();

            // Recompute from what's left in the ledger rather than increment/decrement
            // the current balance by this row's amount -- correct even when the
            // reversed transaction wasn't the chronologically last one on the account.
            $this->savingsService->recalculateLedger($account);
        }
    }

    // ── Fixed Deposit — creation / maturity / payout / interest ──────────────

    private function reverseFixedDepositImpact(Transaction $transaction): void
    {
        $deposit = FixedDeposit::withTrashed()->find($transaction->module_id);
        if (!$deposit) {
            return;
        }

        $desc      = strtolower($transaction->description ?? '');
        $payableId = Account::where('account_code', '2003')->value('id');
        $transaction->loadMissing('lines');

        // Creation / placement from savings or cash — remove FD (soft) and restore savings statement
        if (str_contains($desc, 'fixed deposit placement') || str_contains($desc, 'fixed deposit creation')) {
            SavingsTransaction::where('transaction_id', $transaction->id)->each(function ($st) {
                $account = SavingsAccount::find($st->savings_account_id);
                $st->delete();
                if ($account) {
                    $this->savingsService->recalculateLedger($account);
                }
            });
            $deposit->delete();

            return;
        }

        // FD early break — interest-only GL row (restore accrued on sub-ledger)
        if (str_contains($desc, 'early break') && str_contains($desc, 'interest reversal')) {
            $restore = $payableId ? (float) $transaction->lines->where('account_id', $payableId)->sum('debit') : 0;
            if ($restore > 0) {
                $deposit->increment('accrued_interest', $restore);
            }

            return;
        }

        // Periodic interest accrual posting
        if (str_contains($desc, 'interest accrual')) {
            $cut = $payableId ? (float) $transaction->lines->where('account_id', $payableId)->sum('credit') : 0;
            if ($cut > 0) {
                $deposit->decrement('accrued_interest', min($cut, $deposit->accrued_interest));
            }

            return;
        }

        // Maturity to savings or cash — reopen FD as active, unwind savings deposit line
        if (str_contains($desc, 'fixed deposit maturity')) {
            SavingsTransaction::where('transaction_id', $transaction->id)->each(function ($st) {
                $account = SavingsAccount::find($st->savings_account_id);
                $st->delete();
                if ($account) {
                    $this->savingsService->recalculateLedger($account);
                }
            });
            if ($deposit->trashed()) {
                $deposit->restore();
            }
            $deposit->update(['status' => 'active', 'closed_date' => null]);

            return;
        }

        // Early break — principal returned to savings or cash
        if (str_contains($desc, 'early break') && (str_contains($desc, 'principal return') || str_contains($desc, 'principal cash'))) {
            SavingsTransaction::where('transaction_id', $transaction->id)->each(function ($st) {
                $account = SavingsAccount::find($st->savings_account_id);
                $st->delete();
                if ($account) {
                    $this->savingsService->recalculateLedger($account);
                }
            });
            if ($deposit->trashed()) {
                $deposit->restore();
            }
            $deposit->update(['status' => 'active', 'closed_date' => null]);
        }
    }

    // ── Group — deposit / withdrawal / interest / transfer ───────────────────

    private function reverseGroupTransactionImpact(Transaction $transaction): void
    {
        $groupTxns = GroupTransaction::where('journal_transaction_id', $transaction->id)->get();

        foreach ($groupTxns as $gt) {
            $member = \App\Models\GroupMember::find($gt->member_id);
            if (!$member) { $gt->delete(); continue; }

            $isCredit = in_array($gt->type, ['deposit', 'interest']);
            $isDebit  = in_array($gt->type, ['withdrawal', 'transfer_out']);

            if ($isCredit) {
                $member->decrement('balance', $gt->amount);
            } elseif ($isDebit) {
                $member->increment('balance', $gt->amount);
            }

            $gt->delete();
        }

        // Also reverse any linked savings transaction (transfer_out creates one)
        SavingsTransaction::where('transaction_id', $transaction->id)->each(function ($st) {
            $account = SavingsAccount::find($st->savings_account_id);
            $st->delete();
            if ($account) {
                $this->savingsService->recalculateLedger($account);
            }
        });
    }

    // ── Manual — reverse auto-detected sub-ledger effects ────────────────────

    private function reverseManualSubLedgers(Transaction $transaction): void
    {
        // Reverse any savings transactions created by auto-detection
        SavingsTransaction::where('transaction_id', $transaction->id)->each(function ($st) {
            $account = SavingsAccount::find($st->savings_account_id);
            $st->delete();
            if ($account) {
                $this->savingsService->recalculateLedger($account);
            }
        });

        // Reverse any share transactions created by auto-detection
        \App\Models\ShareTransaction::where('journal_transaction_id', $transaction->id)->each(function ($st) {
            $share = \App\Models\MemberShare::find($st->share_id);
            if ($share) {
                if ($st->type === 'payment') {
                    $newPaid = max(0, $share->amount_paid - $st->amount);
                } else {
                    $newPaid = min($share->share_value, $share->amount_paid + $st->amount);
                }
                $newStatus = $newPaid >= $share->share_value ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid');
                $share->update(['amount_paid' => $newPaid, 'status' => $newStatus]);
            }
            $st->delete();
        });

        // Reverse loan principal reductions (re-add credit amounts to outstanding_principal)
        $transaction->loadMissing('lines');
        $lineAccountIds = $transaction->lines->pluck('account_id')->unique()->filter();
        $codeMap         = Account::whereIn('id', $lineAccountIds)->pluck('account_code', 'id');
        $loanCodes       = ['1101', '1102', '1103'];

        $loanProductsByReceivable = LoanProduct::whereIn('receivable_account_id', $lineAccountIds)
            ->get()
            ->groupBy('receivable_account_id');

        $fdProductsByLiability = FixedDepositProduct::whereIn('deposit_liability_account_id', $lineAccountIds)
            ->get()
            ->groupBy('deposit_liability_account_id');

        foreach ($transaction->lines as $line) {
            if (!$line->client_id) continue;

            $accId = (int) $line->account_id;
            $code  = $codeMap[$accId] ?? '';

            // Membership fee (4008 credit on original = fee collected)
            if ($line->credit > 0 && $code === '4008') {
                $client = Client::find($line->client_id);
                if ($client) {
                    $newPaid   = max(0, $client->membership_fee_paid - $line->credit);
                    $newStatus = $newPaid <= 0 ? 'unpaid' : ($newPaid >= $client->membership_fee ? 'paid' : 'partial');
                    $client->update(['membership_fee_paid' => $newPaid, 'membership_fee_status' => $newStatus]);
                }
            }

            // FD principal adjustments on liability account
            if ($fdProductsByLiability->has($accId)) {
                $productIds = $fdProductsByLiability->get($accId)->pluck('id');
                $fd         = FixedDeposit::where('client_id', $line->client_id)
                    ->whereIn('product_id', $productIds)
                    ->orderByDesc('id')
                    ->first();
                if ($fd) {
                    if ($line->credit > 0) {
                        $fd->update(['principal' => max(0, $fd->principal - $line->credit)]);
                    }
                    if ($line->debit > 0) {
                        $fd->increment('principal', $line->debit);
                    }
                }
            }

            // Loan principal repayment reversal
            if ($line->credit <= 0) continue;
            $isLoanReceivable = $loanProductsByReceivable->has($accId)
                || in_array($code, $loanCodes, true);
            if (!$isLoanReceivable) continue;

            $loan = Loan::where('client_id', $line->client_id)
                ->whereIn('status', ['active', 'defaulted', 'closed'])
                ->orderByDesc('id')
                ->first();
            if (!$loan) continue;

            $loan->update([
                'outstanding_principal' => $loan->outstanding_principal + $line->credit,
                'status'                => $loan->status === 'closed' ? 'active' : $loan->status,
            ]);
        }
    }
}
