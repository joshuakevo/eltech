<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Loan;
use App\Models\LoanGuarantor;
use App\Models\LoanProduct;
use App\Models\SavingsAccount;
use App\Services\LoanService;
use App\Services\SavingsService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class LoanController extends Controller
{
    public function __construct(
        protected LoanService $loanService,
        protected SavingsService $savingsService,
    ) {}

    public function index(Request $request)
    {
        $lockedUpProductId = LoanProduct::where('name', 'Locked-Up Loans')->value('id');
        $type = in_array($request->type, ['locked-up', 'closed']) ? $request->type : 'normal';

        $filtered = Loan::query()
            ->when($lockedUpProductId && $type !== 'closed', fn($q) => $type === 'locked-up'
                ? $q->where('loan_product_id', $lockedUpProductId)
                : $q->where(fn($q2) => $q2->where('loan_product_id', '!=', $lockedUpProductId)->orWhereNull('loan_product_id')))
            ->when($type === 'closed', fn($q) => $q->where('status', 'closed'))
            ->when($type !== 'closed' && !$request->status, fn($q) => $q->whereNotIn('status', ['closed', 'written_off']))
            ->when($type !== 'closed' && $request->status, fn($q) => $q->where('status', $request->status))
            ->when($request->search, fn($q) => $q->where(fn($q1) => $q1->where('loan_number', 'like', "%{$request->search}%")
                ->orWhereHas('client', fn($q2) => $q2->where('name', 'like', "%{$request->search}%"))))
            ->when($request->loan_product_id, fn($q) => $q->where('loan_product_id', $request->loan_product_id))
            ->when($request->segment_id, fn($q) => $q->whereHas('client', fn($q2) => $q2->where('segment_id', $request->segment_id)))
            ->when($request->relationship_manager_id, fn($q) => $q->whereHas('client', fn($q2) => $q2->where('relationship_manager_id', $request->relationship_manager_id)));

        // Date of the latest repayment / recovery on each loan
        $withLastPaid = fn($q) => $q->withMax(['repayments as last_paid_date' => fn($r) => $r->reorder()], 'payment_date');
        // Pending applications (not disbursed yet) first, newest application on top
        $sorted = fn($q) => $request->sort === 'last_paid'
            ? $q->orderByRaw("status = 'pending' DESC")->orderByRaw('last_paid_date IS NOT NULL')->orderBy('last_paid_date')->orderBy('loan_number')
            : $q->orderByRaw("status = 'pending' DESC")->orderByDesc('disbursement_date')->orderByDesc('id');

        $totalOutstanding = (clone $filtered)->sum('outstanding_principal');
        $totalInterest    = (clone $filtered)->sum('outstanding_interest');
        $totalCount       = (clone $filtered)->count();

        if ($request->format === 'pdf') {
            $all = $sorted($withLastPaid((clone $filtered)->with('client', 'product')))->get();
            $pdf = Pdf::loadView('pdf.loans', [
                'loans'            => $all,
                'totalOutstanding' => $totalOutstanding,
                'totalInterest'    => $totalInterest,
                'totalCount'       => $totalCount,
                'type'             => $type,
            ])->setPaper('a4', 'landscape');
            return $pdf->download('loans-' . now()->format('Y-m-d') . '.pdf');
        }

        if ($request->format === 'excel') {
            $all = $sorted($withLastPaid((clone $filtered)->with('client.segment', 'client.relationshipManager', 'product')))->get();
            $header = $type === 'locked-up'
                ? ['Loan #', 'Client', 'Client #', 'Segment', 'Relationship Manager', 'Product', 'Principal', 'Interest', 'Disbursed', 'Last Recovery', 'Status']
                : ['Loan #', 'Client', 'Client #', 'Segment', 'Relationship Manager', 'Product', 'Principal', 'Outstanding', 'Disbursed', 'Last Repayment', 'Status'];
            $rows = [$header];
            foreach ($all as $loan) {
                $rows[] = [
                    $loan->loan_number,
                    $loan->client->name ?? '',
                    $loan->client->client_number ?? '',
                    $loan->client->segment->name ?? '',
                    $loan->client->relationshipManager->name ?? '',
                    $loan->product->name ?? '',
                    $loan->principal,
                    $type === 'locked-up' ? $loan->outstanding_interest : $loan->outstanding_principal,
                    $loan->disbursement_date ? $loan->disbursement_date->format('Y-m-d') : '',
                    $loan->last_paid_date ? \Carbon\Carbon::parse($loan->last_paid_date)->format('Y-m-d') : '',
                    ucfirst($loan->status),
                ];
            }
            $rows[] = $type === 'locked-up'
                ? ['', '', '', '', '', 'TOTAL', $totalOutstanding, $totalInterest, '', '', $totalCount . ' loans']
                : ['', '', '', '', '', 'TOTAL', '', $totalOutstanding, '', '', $totalCount . ' loans'];
            return $this->csvDownload($rows, 'loans-' . now()->format('Y-m-d'));
        }

        $loans = $sorted($withLastPaid($filtered->with('client.segment', 'client.relationshipManager', 'product')))
            ->paginate(20);
        $segments = \App\Models\ClientSegment::orderBy('name')->get(['id', 'name']);
        $managers = \App\Models\User::where('is_relationship_manager', true)->orderBy('name')->get(['id', 'name']);
        $products = LoanProduct::when($lockedUpProductId, fn($q) => $q->where('id', '!=', $lockedUpProductId))->orderBy('name')->get(['id', 'name']);

        return view('loans.index', compact('loans', 'totalOutstanding', 'totalInterest', 'totalCount', 'type', 'segments', 'managers', 'products'));
    }

    public function create(Request $request)
    {
        $clients  = Client::where('status', 'active')->orderBy('name')->get();
        $products = LoanProduct::where('is_active', true)->get();
        $selectedClient = $request->client_id ? Client::find($request->client_id) : null;

        return view('loans.create', compact('clients', 'products', 'selectedClient'));
    }

    /**
     * "Run Loans" — active loans grouped by their anniversary day-of-month
     * (the disbursement day, which every installment due date is anchored
     * to), so a collector can pick a date and see everyone due that day
     * along with when each one last paid.
     */
    public function run(Request $request, \App\Services\LoanInterestService $interest)
    {
        $date = $request->date ? \Carbon\Carbon::parse($request->date)->startOfDay() : today();
        $day  = $date->day;

        $lockedUpProductId = LoanProduct::where('name', 'Locked-Up Loans')->value('id');

        // Loans due on this date: anniversary day-of-month, or an installment falling on the date
        // (covers month-end due dates that shift, e.g. 31st -> 30th).
        // Active and defaulted loans (overdue loans keep being charged interest); Locked-Up excluded below.
        $loans = Loan::with(['client.savingsAccounts' => fn ($q) => $q->where('status', 'active')->with('product'), 'product'])
            ->whereIn('status', ['active', 'defaulted'])
            ->whereNotNull('disbursement_date')
            ->where(fn ($q) => $q->whereRaw('DAY(disbursement_date) = ?', [$day])
                ->orWhereHas('schedules', fn ($s) => $s->whereDate('due_date', $date->toDateString())))
            ->when($lockedUpProductId, fn ($q) => $q->where(fn ($q2) => $q2
                ->where('loan_product_id', '!=', $lockedUpProductId)
                ->orWhereNull('loan_product_id')))
            ->when($request->search, fn ($q) => $q->where(fn ($q2) => $q2->where('loan_number', 'like', "%{$request->search}%")
                ->orWhereHas('client', fn ($q3) => $q3->where('name', 'like', "%{$request->search}%"))))
            ->get()
            ->sortBy(fn ($loan) => $loan->client->name ?? '')
            ->values();

        // Preview = the real run, rolled back -- so what you see is exactly what Run will do.
        $previews = $loans->mapWithKeys(fn ($loan) => [$loan->id => $interest->preview($loan, $date)]);

        $totals = [
            'principal' => $loans->sum('outstanding_principal'),
            'interest'  => $loans->sum('outstanding_interest'),
            'charge'    => $previews->sum(fn ($p) => collect($p['steps'])->sum('accrued')),
            'recover'   => $previews->sum(fn ($p) => collect($p['steps'])->sum(fn ($s) => $s['recovery']['recovered'] ?? 0)),
            'expected'  => $previews->sum(fn ($p) => collect($p['steps'])->sum(fn ($s) => $s['recovery']['expected'] ?? 0)),
        ];
        $totalCount = $loans->count();

        // Runs already recorded for this date (can be undone)
        $runsDone = \App\Models\LoanRun::with('loan.client', 'createdBy')->where('run_date', $date->toDateString())
            ->where('status', 'applied')->orderByDesc('id')->get();

        return view('loans.run', compact('loans', 'previews', 'date', 'day', 'totals', 'totalCount', 'runsDone'));
    }

    /** Undo Run Loans steps: one step (run_id), one loan's steps for the date, or every step for the date. */
    public function runUndo(Request $request, \App\Services\LoanInterestService $interest)
    {
        $request->validate([
            'date'    => 'required|date',
            'run_id'  => 'nullable|integer',
            'loan_id' => 'nullable|integer',
        ]);
        $runs = \App\Models\LoanRun::with('loan')->where('status', 'applied')
            ->when($request->run_id, fn ($q) => $q->whereKey($request->run_id))
            ->when(!$request->run_id, fn ($q) => $q->where('run_date', $request->date))
            ->when($request->loan_id, fn ($q) => $q->where('loan_id', $request->loan_id))
            ->get();

        [$done, $errors] = $interest->undoMany($runs);

        return redirect()->route('loans.run', ['date' => $request->date])
            ->with($errors ? 'error' : 'success', "Undid {$done} run step(s)." . ($errors ? ' Not undone: ' . implode(' | ', $errors) : ' Interest charges, recoveries, savings withdrawals and journals removed; loans restored.'));
    }

    public function resetForm(Request $request, \App\Services\LoanResetService $reset)
    {
        $from  = \Carbon\Carbon::parse($request->from ?: \App\Services\LoanInterestService::TRANSFER_DATE)->addDay()->startOfDay();
        if ($request->from) {
            $from = \Carbon\Carbon::parse($request->from)->startOfDay();
        }
        $plans = $reset->plan($from, $request->search);
        return view('loans.reset', compact('plans', 'from'));
    }

    public function resetExecute(Request $request, \App\Services\LoanResetService $reset)
    {
        $request->validate([
            'from'       => 'required|date',
            'loan_ids'   => 'required|array|min:1',
            'loan_ids.*' => 'integer|exists:loans,id',
            'confirm'    => 'required|in:RESET',
        ], ['confirm.in' => 'Type RESET (in capitals) to confirm.']);
        $from = \Carbon\Carbon::parse($request->from)->startOfDay();

        [$done, $skipped] = $reset->execute($from, $request->loan_ids);

        return redirect()->route('loans.reset', ['from' => $from->toDateString()])
            ->with('reset_results', ['done' => $done, 'skipped' => $skipped])
            ->with('success', count($done) . ' loan(s) reset from ' . $from->format('d M Y') . '.' . ($skipped ? ' ' . count($skipped) . ' skipped.' : ''));
    }

    /** Runs the selected loans for the date: charge day-based interest, recover from savings. */
    public function runProcess(Request $request, \App\Services\LoanInterestService $interest)
    {
        $request->validate([
            'date'       => ['required', 'date', 'before_or_equal:today'],
            'loan_ids'   => 'required|array|min:1',
            'loan_ids.*' => 'integer|exists:loans,id',
        ]);
        $date = \Carbon\Carbon::parse($request->date)->startOfDay();

        $results = [];
        $batch = (string) \Illuminate\Support\Str::uuid();
        foreach (Loan::with('client')->whereIn('id', $request->loan_ids)->get() as $loan) {
            try {
                $r = $interest->run($loan, $date, $batch);
            } catch (\Throwable $e) {
                $r = ['loan_id' => $loan->id, 'steps' => [], 'errors' => [$e->getMessage()]];
            }
            $results[] = [
                'loan'      => $loan->loan_number,
                'client'    => $loan->client->name ?? '—',
                'charged'   => round(collect($r['steps'])->sum('accrued'), 2),
                'recovered' => round(collect($r['steps'])->sum(fn ($s) => $s['recovery']['recovered'] ?? 0), 2),
                'expected'  => round(collect($r['steps'])->sum(fn ($s) => $s['recovery']['expected'] ?? 0), 2),
                'errors'    => $r['errors'] ?? [],
            ];
        }

        $ok = collect($results)->filter(fn ($r) => !$r['errors'])->count();
        return redirect()->route('loans.run', ['date' => $date->toDateString()])
            ->with('run_results', $results)
            ->with('success', "Run complete for {$date->format('d M Y')}: {$ok} of " . count($results) . ' loans processed, '
                . number_format(collect($results)->sum('charged'), 0) . ' interest charged, '
                . number_format(collect($results)->sum('recovered'), 0) . ' recovered from savings.');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'client_id'       => 'required|exists:clients,id',
            'loan_product_id' => 'required|exists:loan_products,id',
            'principal'       => 'required|numeric|min:1',
            'interest_rate'   => 'nullable|numeric|min:0',
            'interest_method' => 'nullable|in:flat,reducing',
            'term_months'     => 'nullable|integer|min:1',
            'notes'           => 'nullable|string',
            // Guarantors
            'guarantors'                    => 'nullable|array',
            'guarantors.*.name'             => 'required_with:guarantors|string|max:100',
            'guarantors.*.phone'            => 'nullable|string|max:20',
            'guarantors.*.id_number'        => 'nullable|string|max:30',
            'guarantors.*.relationship'     => 'nullable|string|max:50',
            'guarantors.*.address'          => 'nullable|string|max:200',
            'guarantors.*.employer'         => 'nullable|string|max:100',
            'guarantors.*.monthly_income'   => 'nullable|numeric|min:0',
        ]);

        $loan = $this->loanService->createLoan($data);

        // Save guarantors
        if (!empty($data['guarantors'])) {
            foreach ($data['guarantors'] as $g) {
                if (empty(trim($g['name'] ?? ''))) continue;
                LoanGuarantor::create([
                    'loan_id'       => $loan->id,
                    'name'          => $g['name'],
                    'phone'         => $g['phone'] ?? null,
                    'id_number'     => $g['id_number'] ?? null,
                    'relationship'  => $g['relationship'] ?? null,
                    'address'       => $g['address'] ?? null,
                    'employer'      => $g['employer'] ?? null,
                    'monthly_income'=> $g['monthly_income'] ?? null,
                ]);
            }
        }

        return redirect()->route('loans.show', $loan)->with('success', 'Loan application created. Pending disbursement.');
    }

    public function show(Loan $loan)
    {
        $loan->load('client', 'product', 'schedules', 'repayments.receivedBy', 'createdBy', 'guarantors');
        $schedulePreview = $loan->status === 'pending'
            ? $this->loanService->previewSchedule($loan)
            : [];

        // Savings accounts for this client (for fee deduction)
        $clientSavingsAccounts = $loan->status === 'pending'
            ? SavingsAccount::where('client_id', $loan->client_id)->where('status', 'active')->with('product')->get()
            : collect();

        $currentPenalty   = $this->loanService->calculatePenaltyPublic($loan);
        $penaltyBreakdown = $this->loanService->penaltyBreakdown($loan);

        // What the loan owes as at a date (default today): interest since the last Run Loans charge is worked out
        // by days, the same figure as an early settlement on the repay form — so anyone viewing the loan sees today's
        // balance without running loans. Nothing is saved.
        $asAt = null;
        if (in_array($loan->status, ['active', 'defaulted'], true)) {
            $asAtDate = request('as_at');
            $asAtDate = $asAtDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asAtDate) ? $asAtDate : today()->toDateString();
            // Not before the date interest counts from: the last charge, else the later of disbursement / transfer.
            $lastCharge = $loan->interest_accrued_to?->toDateString()
                ?? max((string) $loan->disbursement_date?->toDateString(), \App\Services\LoanInterestService::transferDateFor($loan));
            if ($asAtDate < $lastCharge) {
                $asAtDate = $lastCharge;
            }
            try {
                $asAt = $this->loanService->calculateEarlySettlement($loan, $asAtDate) + ['date' => $asAtDate, 'last_charge' => $lastCharge];
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $paymentSourceAccounts = $loan->status === 'pending'
            ? \App\Models\Account::where('is_payment_source', true)->where('is_active', true)->orderBy('account_code')->get()
            : collect();

        $corrections    = \App\Models\LoanCorrection::with('createdBy', 'transaction', 'offsetAccount')
            ->where('loan_id', $loan->id)->latest('id')->get();
        $offsetAccounts = app(\App\Services\LoanCorrectionService::class)->offsetAccounts();

        return view('loans.show', compact('loan', 'schedulePreview', 'clientSavingsAccounts', 'currentPenalty', 'penaltyBreakdown', 'paymentSourceAccounts', 'corrections', 'offsetAccounts', 'asAt'));
    }

    // ── Balance correction ──────────────────────────────────────────────────

    private function correctionInput(Request $request): array
    {
        $request->validate([
            'as_at_date'        => 'required|date',
            'principal'         => 'required|numeric|min:0',
            'interest'          => 'nullable|numeric|min:0',
            'installment'       => 'nullable|numeric|min:0',
            'journal_date'      => 'nullable|date',
            'offset_account_id' => 'nullable|integer',
            'no_journal'        => 'nullable|boolean',
            'term_months'       => 'nullable|integer|min:1|max:600',
        ]);
        return $request->only(['as_at_date', 'principal', 'interest', 'installment', 'journal_date', 'offset_account_id', 'no_journal', 'term_months']);
    }

    /** JSON preview of a correction (nothing is saved). */
    public function correctionPreview(Request $request, Loan $loan, \App\Services\LoanCorrectionService $corrections)
    {
        return response()->json($corrections->build($loan, $this->correctionInput($request)));
    }

    public function correct(Request $request, Loan $loan, \App\Services\LoanCorrectionService $corrections)
    {
        $input = $this->correctionInput($request);
        $request->validate(['reason' => 'required|string|max:500']);

        $correction = $corrections->apply($loan, $input, $request->reason);

        return redirect()->route('loans.show', $loan)->with('success',
            'Loan balances corrected: principal ' . number_format($correction->new_principal, 0)
            . ', interest ' . number_format($correction->new_interest, 0)
            . ($correction->transaction ? '. Adjustment journal ' . $correction->transaction->reference . ' posted.' : '. No journal posted.'));
    }

    public function undoCorrection(Request $request, Loan $loan, \App\Models\LoanCorrection $correction, \App\Services\LoanCorrectionService $corrections)
    {
        abort_unless((int) $correction->loan_id === (int) $loan->id, 404);
        $request->validate(['reversal_date' => ['nullable', 'date', 'before_or_equal:today']]);
        // Schedules rebuilt by a top-up or a move to active loans are undone with that action, not on their own
        if (\App\Models\LoanTopUp::where('correction_id', $correction->id)->where('status', 'applied')->exists()) {
            return redirect()->route('loans.show', $loan)->with('error', 'This schedule was rebuilt by a top-up. Undo the top-up instead.');
        }
        if (\App\Models\LoanActivation::where('correction_id', $correction->id)->where('status', 'applied')->exists()) {
            return redirect()->route('loans.show', $loan)->with('error', 'This schedule was rebuilt by the move to active loans. Undo the move instead.');
        }
        $corrections->undo($correction, true, $request->reversal_date);

        return redirect()->route('loans.show', $loan)->with('success', 'Correction undone — balances and schedule restored.');
    }

    /** Locked-Up → active loans: dry run (JSON). */
    public function activationPreview(Request $request, Loan $loan, \App\Services\LockedUpActivationService $activations)
    {
        return response()->json($activations->preview($loan, $request->only(['loan_product_id', 'start_date', 'interest_rate', 'interest_method', 'term_months', 'installment'])));
    }

    public function activate(Request $request, Loan $loan, \App\Services\LockedUpActivationService $activations)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        $activation = $activations->activate($loan, $request->only(['loan_product_id', 'start_date', 'interest_rate', 'interest_method', 'term_months', 'installment']), $request->reason);

        return redirect()->route('loans.show', $loan)->with('success', "Moved to {$activation->toProduct->name} from "
            . $activation->start_date->format('d M Y') . '. Run Loans will now charge interest and recover installments.');
    }

    public function undoActivation(Loan $loan, \App\Models\LoanActivation $activation, \App\Services\LockedUpActivationService $activations)
    {
        abort_unless((int) $activation->loan_id === (int) $loan->id, 404);
        $activations->undo($activation);

        return redirect()->route('loans.show', $loan)->with('success', 'Move undone — the loan is back in Locked-Up Loans.');
    }

    /** Back-dated loan (e.g. a top-up dated before 31/07/2026): count interest and penalties from its own start, or back. */
    public function backdatedInterest(Request $request, Loan $loan, \App\Services\LoanInterestService $interest)
    {
        $on = $request->boolean('on');
        try {
            $interest->setBackdated($loan, $on);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        return redirect()->route('loans.show', $loan)->with('success', $on
            ? 'Interest and penalties now count from the loan start date. Run Loans will catch up every installment from then.'
            : 'The loan counts from 31/07/2026 again.');
    }

    public function disburse(Request $request, Loan $loan)
    {
        $request->validate([
            'disbursement_date'        => ['required', 'date', 'before_or_equal:today', new \App\Rules\DateInOpenPeriod()],
            'disbursement_account_id'  => 'required|exists:accounts,id',
            'application_fee_amount'   => 'required|numeric|min:0',
            'application_fee_method'   => 'required|in:loan,savings',
            'management_fee_rate'      => 'required|numeric|min:0|max:100',
            'management_fee_method'    => 'required|in:loan,savings',
            'insurance_fee_rate'       => 'required|numeric|min:0|max:100',
            'insurance_fee_method'     => 'required|in:loan,savings',
            'fee_savings_account_id'   => 'nullable|exists:savings_accounts,id',
        ]);

        // Savings account required if any fee method is savings
        $needsSavings = in_array('savings', [
            $request->application_fee_method,
            $request->management_fee_method,
            $request->insurance_fee_method,
        ]);
        if ($needsSavings && empty($request->fee_savings_account_id)) {
            return back()->withErrors(['fee_savings_account_id' => 'A savings account is required when any fee is set to deduct from savings.'])->withInput();
        }

        if ($loan->status !== 'pending') {
            return back()->with('error', 'Only pending loans can be disbursed.');
        }

        try {
            $this->loanService->disburseLoan($loan, $request->disbursement_date, [
                'disbursement_account_id' => $request->disbursement_account_id,
                'savings_account_id'      => $request->fee_savings_account_id,
                'application_fee_amount'  => $request->application_fee_amount,
                'application_fee_method'  => $request->application_fee_method,
                'management_fee_rate'     => $request->management_fee_rate,
                'management_fee_method'   => $request->management_fee_method,
                'insurance_fee_rate'      => $request->insurance_fee_rate,
                'insurance_fee_method'    => $request->insurance_fee_method,
            ]);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('loans.show', $loan)->with('success', 'Loan disbursed successfully. Schedule generated.');
    }

    public function repayForm(Loan $loan)
    {
        if (!$loan->acceptsRepayment()) {
            return back()->with('error', 'Only active loans can accept repayments.');
        }

        $loan->load('client', 'product', 'schedules');

        // Next unpaid/partial installment
        $nextInstallment = $loan->schedules
            ->whereIn('status', ['pending', 'partial', 'overdue'])
            ->sortBy('installment_no')
            ->first();

        // Overdue installments count
        $overdueInstallments = $loan->schedules
            ->filter(fn($s) => $s->isOverdue() && $s->status !== 'paid');

        // Amount owed on overdue installments (excluding penalty)
        $overdueAmount = $overdueInstallments->sum(
            fn($s) => ($s->principal_due - $s->principal_paid) + ($s->interest_due - $s->interest_paid)
        );

        // Suggested = next installment remaining (principal + interest)
        $suggestedAmount = $nextInstallment
            ? round(($nextInstallment->principal_due - $nextInstallment->principal_paid) + ($nextInstallment->interest_due - $nextInstallment->interest_paid), 2)
            : round($loan->total_outstanding, 2);

        // Client savings accounts
        $savingsAccounts = \App\Models\SavingsAccount::where('client_id', $loan->client_id)
            ->where('status', 'active')
            ->with('product')
            ->get();

        // Penalty
        $penaltyDue = $this->loanService->calculatePenaltyPublic($loan);

        // Early settlement amount (principal + interest due to today only)
        $earlySettlement = $this->loanService->calculateEarlySettlement($loan, today()->toDateString());

        // Schedules as JSON for JS allocation preview
        $schedulesJson = $loan->schedules
            ->whereIn('status', ['pending', 'partial', 'overdue'])
            ->sortBy('installment_no')
            ->values()
            ->map(fn($s) => [
                'installment_no' => $s->installment_no,
                'interest_rem'   => round(max(0, $s->interest_due - $s->interest_paid), 2),
                'principal_rem'  => round(max(0, $s->principal_due - $s->principal_paid), 2),
            ]);

        $paymentSourceAccounts = \App\Models\Account::where('is_payment_source', true)->where('is_active', true)->orderBy('account_code')->get();

        return view('loans.repay', compact(
            'loan', 'nextInstallment', 'overdueInstallments', 'overdueAmount',
            'suggestedAmount', 'savingsAccounts', 'penaltyDue', 'earlySettlement', 'schedulesJson', 'paymentSourceAccounts'
        ));
    }

    /**
     * Live penalty preview for the repayment form: recomputes penalty as of
     * whatever payment_date the cashier has selected (not today), so a
     * backdated recovery date shows the same $0 (or reduced) penalty it will
     * actually be charged on submit.
     */
    public function penaltyPreview(Request $request, Loan $loan)
    {
        $request->validate(['payment_date' => 'required|date']);

        return response()->json([
            'penalty' => $this->loanService->calculatePenaltyPublic($loan, $request->payment_date),
            'early_settlement' => $loan->status === 'active' || $loan->isLockedUp()
                ? $this->loanService->calculateEarlySettlement($loan, \Carbon\Carbon::parse($request->payment_date)->toDateString()) : null,
        ]);
    }

    public function repay(Request $request, Loan $loan)
    {
        $request->validate([
            'payment_date'              => ['required', 'date', 'before_or_equal:today', new \App\Rules\DateInOpenPeriod()],
            'amount'                    => 'required|numeric|min:0.01',
            'payment_source_account_id' => 'required',
            'savings_account_id'        => 'required_if:payment_source_account_id,savings|nullable|exists:savings_accounts,id',
            'reference'                 => 'nullable|string|max:100|unique:transactions,reference',
            'notes'                     => 'nullable|string',
        ]);

        $isSavings = $request->payment_source_account_id === 'savings';
        $request->merge([
            'payment_method'            => $isSavings ? 'savings' : 'direct',
            'payment_source_account_id' => $isSavings ? null : (int) $request->payment_source_account_id,
            'reference'                 => $request->reference ?: 'LR-' . $loan->loan_number . '-' . now()->format('YmdHis'),
        ]);

        if (!$loan->acceptsRepayment()) {
            return back()->with('error', 'Only active loans can accept repayments.');
        }

        $settle = $request->boolean('early_settlement') && !$loan->isLockedUp();
        if ($settle) {
            // Early settlement: interest by days to the payment date
            $quote = $this->loanService->calculateEarlySettlement($loan, $request->payment_date);
            if (abs($request->amount - $quote['total']) > 1) {
                return back()->withErrors(['amount' => 'Early settlement on ' . \Carbon\Carbon::parse($request->payment_date)->format('d M Y') . ' is ' . number_format($quote['total'], 2) . ' — the amount was changed. Choose Early Settlement again or enter a normal repayment.'])->withInput();
            }
            $request->merge(['amount' => $quote['total'], 'settle' => true, 'notes' => trim(($request->notes ? $request->notes . ' — ' : '') . "Early settlement: interest {$quote['days']} days from " . \Carbon\Carbon::parse($quote['from'])->format('d M Y'))]);
        } else {
            $owed = $this->loanService->amountOwed($loan, $request->payment_date);
            if ($request->amount > $owed + 0.01) {
                return back()->withErrors(['amount' => 'On ' . \Carbon\Carbon::parse($request->payment_date)->format('d M Y') . ' this loan owes ' . number_format($owed, 2)
                    . ' (principal + interest charged so far + penalty). Enter at most that, or use Early Settlement to close it.'])->withInput();
            }
        }

        // Deduct from savings account if payment method is savings
        // Withdrawal and repayment are saved together or not at all
        \Illuminate\Support\Facades\DB::beginTransaction();
        $withdrawal = null;
        if ($request->payment_method === 'savings' && $request->savings_account_id) {
            $savingsAccount = SavingsAccount::findOrFail($request->savings_account_id);
            try {
                $withdrawal = $this->savingsService->withdraw(
                    $savingsAccount,
                    $request->amount,
                    $request->payment_date,
                    "Loan repayment - {$loan->loan_number}",
                    null,  // let accounting auto-generate; user's reference is reserved for the loan repayment journal
                    0.0,   // no withdrawal fee on loan recoveries
                    loanRecovery: true   // may use the whole balance, down to 0
                );
            } catch (\InvalidArgumentException $e) {
                \Illuminate\Support\Facades\DB::rollBack();
                return back()->with('error', 'Savings withdrawal failed: ' . $e->getMessage())->withInput();
            }
        }

        try {
            $repayment = $this->loanService->processRepayment($loan, $request->all());
            if ($withdrawal) {
                $repayment->update(['savings_transaction_id' => $withdrawal->id]);
            }
            \Illuminate\Support\Facades\DB::commit();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            if ($e instanceof \InvalidArgumentException) {
                return back()->withErrors(['amount' => $e->getMessage()])->withInput();
            }
            throw $e;
        }

        return redirect()->route('loans.show', $loan)->with('success', 'Repayment processed successfully.');
    }

    public function storeGuarantor(Request $request, Loan $loan)
    {
        $data = $request->validate([
            'name'          => 'required|string|max:100',
            'phone'         => 'nullable|string|max:20',
            'id_number'     => 'nullable|string|max:30',
            'relationship'  => 'nullable|string|max:50',
            'address'       => 'nullable|string|max:200',
            'employer'      => 'nullable|string|max:100',
            'monthly_income'=> 'nullable|numeric|min:0',
        ]);

        LoanGuarantor::create(array_merge($data, ['loan_id' => $loan->id]));

        return back()->with('success', 'Guarantor added successfully.');
    }

    public function destroyGuarantor(Loan $loan, LoanGuarantor $guarantor)
    {
        abort_if((int) $guarantor->loan_id !== (int) $loan->id, 403);
        $guarantor->delete();
        return back()->with('success', 'Guarantor removed.');
    }

    public function schedule(Loan $loan)
    {
        $loan->load('schedules', 'client', 'product');
        $schedulePreview  = $loan->status === 'pending'
            ? $this->loanService->previewSchedule($loan)
            : [];
        $currentPenalty   = $this->loanService->calculatePenaltyPublic($loan);
        $penaltyBreakdown = $this->loanService->penaltyBreakdown($loan);
        return view('loans.schedule', compact('loan', 'schedulePreview', 'currentPenalty', 'penaltyBreakdown'));
    }

    public function statement(Loan $loan)
    {
        $loan->load(['client', 'product', 'schedules', 'repayments' => fn($q) => $q->with('receivedBy')->orderBy('payment_date')->orderBy('id')]);
        $currentPenalty   = $this->loanService->calculatePenaltyPublic($loan);
        $penaltyBreakdown = $this->loanService->penaltyBreakdown($loan);
        return view('loans.statement', compact('loan', 'currentPenalty', 'penaltyBreakdown'));
    }

    public function statementPdf(Loan $loan)
    {
        $loan->load(['client', 'product', 'schedules', 'repayments' => fn($q) => $q->with('receivedBy')->orderBy('payment_date')->orderBy('id')]);
        $currentPenalty   = $this->loanService->calculatePenaltyPublic($loan);
        $penaltyBreakdown = $this->loanService->penaltyBreakdown($loan);
        $pdf = Pdf::loadView('pdf.loan-statement', compact('loan', 'currentPenalty', 'penaltyBreakdown'))
            ->setPaper('a4', 'portrait');
        return $pdf->download("loan-statement-{$loan->loan_number}.pdf");
    }

    public function schedulePdf(Loan $loan)
    {
        $loan->load('client', 'product', 'schedules');
        $schedulePreview  = $loan->status === 'pending'
            ? $this->loanService->previewSchedule($loan)
            : [];
        $currentPenalty   = $this->loanService->calculatePenaltyPublic($loan);
        $penaltyBreakdown = $this->loanService->penaltyBreakdown($loan);
        $pdf = Pdf::loadView('pdf.loan-schedule', compact('loan', 'schedulePreview', 'currentPenalty', 'penaltyBreakdown'))
            ->setPaper('a4', 'portrait');
        return $pdf->download("loan-schedule-{$loan->loan_number}.pdf");
    }

    public function destroy(Loan $loan)
    {
        if ($loan->status !== 'pending') {
            return back()->with('error', 'Only pending loans can be deleted.');
        }
        $loan->guarantors()->delete();
        $loan->delete();
        return redirect()->route('loans.index')->with('success', 'Pending loan deleted.');
    }
}
