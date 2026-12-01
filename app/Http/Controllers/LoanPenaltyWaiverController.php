<?php

namespace App\Http\Controllers;

use App\Models\Loan;
use App\Models\LoanPenaltyWaiver;
use App\Services\LoanPenaltyWaiverService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Waive penalty pop-up on the loan page (permission: correct loans). */
class LoanPenaltyWaiverController extends Controller
{
    public function __construct(protected LoanPenaltyWaiverService $waivers) {}

    public function store(Request $request, Loan $loan)
    {
        $request->validate([
            'waive_date' => 'required|date|before_or_equal:today',
            'amounts'    => 'required|array',
            'amounts.*'  => 'nullable|numeric|min:0',
            'reason'     => 'required|string|max:500',
        ]);
        $amounts = array_intersect_key($request->input('amounts', []), array_flip((array) $request->input('waive', [])));
        try {
            $w = $this->waivers->waive($loan, $request->waive_date, $amounts, $request->reason);
        } catch (ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }
        return back()->with('success', 'Penalty of ' . number_format($w->amount) . ' waived. No journal — the penalty was never income.');
    }

    public function undo(Loan $loan, LoanPenaltyWaiver $waiver)
    {
        abort_unless((int) $waiver->loan_id === (int) $loan->id, 404);
        try {
            $this->waivers->undo($waiver);
        } catch (ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }
        return back()->with('success', 'Waiver undone — the penalty is owed again.');
    }
}
