<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\FinancialPeriod;
use App\Models\FixedDeposit;
use App\Models\LoanRepayment;
use App\Models\SavingsTransaction;
use App\Models\TransactionLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves a journal line from one payment account to another (e.g. a loan disbursed "from" 1001 Cash on Hand that really
 * went out by mobile money or bank). Only the line's account changes: amounts, members, loans and savings statements
 * are untouched, so it is safe on module journals (loan disbursements, repayments, deposits …) that cannot be edited.
 * Records that remember the payment account (loan repayment, savings row, fixed deposit) are moved with it.
 */
class PaymentAccountChangeService
{
    /** Accounts money can be paid from / into. */
    public function paymentAccounts()
    {
        return Account::where('is_active', true)
            ->where(fn ($q) => $q->where('is_payment_source', true)->orWhere('account_code', '1001'))
            ->orderBy('account_code')->get();
    }

    public function isPaymentAccount(Account $account): bool
    {
        return (bool) $account->is_payment_source || $account->account_code === '1001';
    }

    /** Why this line can't be moved (null = it can). */
    public function blockReason(TransactionLine $line): ?string
    {
        $tx = $line->transaction;
        if (!$tx) {
            return 'Journal not found.';
        }
        if ($tx->isReversed() || $tx->isReversal()) {
            return 'This journal was reversed — change the account before reversing, or post a correcting entry.';
        }
        if (!$line->account || !$this->isPaymentAccount($line->account)) {
            return 'Only cash, bank or mobile money lines (payment accounts) can be moved.';
        }
        if (!FinancialPeriod::isOpen($tx->date)) {
            return 'The period of ' . $tx->date->format('d/m/Y') . ' is closed. Reopen it first.';
        }
        return null;
    }

    public function change(TransactionLine $line, int $newAccountId): void
    {
        $line->loadMissing('transaction', 'account');
        if ($reason = $this->blockReason($line)) {
            throw ValidationException::withMessages(['account_id' => $reason]);
        }
        $new = Account::find($newAccountId);
        if (!$new || !$new->is_active || !$this->isPaymentAccount($new)) {
            throw ValidationException::withMessages(['account_id' => 'Choose an active payment account (cash, bank or mobile money).']);
        }
        $oldId = (int) $line->account_id;
        if ($oldId === (int) $new->id) {
            return;
        }
        $tx = $line->transaction;

        DB::transaction(function () use ($line, $tx, $oldId, $new) {
            $line->update(['account_id' => $new->id]);

            // Records that store which payment account was used
            LoanRepayment::where('transaction_id', $tx->id)->where('payment_source_account_id', $oldId)
                ->update(['payment_source_account_id' => $new->id]);
            SavingsTransaction::where('transaction_id', $tx->id)->where('payment_source_account_id', $oldId)
                ->update(['payment_source_account_id' => $new->id]);
            if ($tx->module === 'fixed_deposit' && $tx->module_id) {
                FixedDeposit::withTrashed()->whereKey($tx->module_id)->where('payment_source_account_id', $oldId)
                    ->update(['payment_source_account_id' => $new->id]);
            }

            $old = Account::find($oldId);
            AuditLog::record('payment_account_changed', "Journal {$tx->reference}: line " . number_format($line->debit + $line->credit, 2)
                . " moved from {$old?->account_code} {$old?->account_name} to {$new->account_code} {$new->account_name}", 'transactions');
        });
    }
}
