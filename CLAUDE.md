# ElTech Finance — Claude Instructions

## Project Overview
Full-stack financial management system (SACCO/MFI) built with Laravel 9, PHP 8.0, MySQL.
App name: **ElTech Finance** | DB: `eltech_finance` | Bootstrap 5.3 CDN (no npm build needed)

---

## Dev Commands
```bash
php artisan serve          # Start development server
php artisan migrate        # Run migrations
php artisan db:seed        # Seed all (accounts, roles, admin user)
php artisan migrate:fresh --seed  # Full reset
```

---

## Architecture

### Service Layer (business logic lives here — not in controllers)
| Service | Responsibility |
|---------|---------------|
| `app/Services/AccountingService.php` | Double-entry GL posting, balance validation |
| `app/Services/LoanService.php` | Loan calculations, amortization schedules, repayments |
| `app/Services/SavingsService.php` | Savings transactions, interest posting |
| `app/Services/FixedDepositService.php` | FD creation, maturity, interest (simple interest) |

### Key Files
- **Routes:** `routes/web.php`
- **Layout:** `resources/views/layouts/app.blade.php`
- **Seeder:** `database/seeders/ChartOfAccountsSeeder.php` (45 GL accounts)
- **Settings:** `app/Models/SystemSetting.php` (org name, etc.)

### Models (core)
`Account`, `Transaction`, `TransactionLine`, `Client`, `Loan`, `LoanProduct`, `LoanSchedule`, `LoanRepayment`, `LoanGuarantor`, `SavingsAccount`, `SavingsProduct`, `SavingsTransaction`, `FixedDeposit`, `FixedDepositProduct`, `MemberShare`, `ShareTransaction`, `Group`, `GroupMember`, `GroupTransaction`, `Branch`, `Employee`, `PayrollRun`, `PayrollItem`, `AuditLog`, `User`, `SystemSetting`

### Key schema additions (recent)
- `transaction_lines.client_id` — nullable FK to `clients`, tags a GL line to a specific member
- `member_shares`: added `liquidated_at`, `liquidation_notes`, `liquidated_by`, `status=liquidated`
- `share_transactions`: audit trail for share payments, revaluations, liquidations

---

## Accounting Rules (CRITICAL — enforce always)

1. **Every financial action must post a double-entry journal entry** via `AccountingService`
2. **Transactions must balance**: `sum(debits) == sum(credits)` — enforced in `AccountingService::validateLines()`
3. **Repayment allocation order**: interest → principal → penalty (penalty last). **Exception — Locked-Up Loans** (recoveries): principal → interest (no schedule, no penalty)
4. **Savings are liabilities**: Deposit = DR Cash (1001) / CR Savings Liability
5. **FD interest formula**: `P × R × T` (simple interest, not compound)
6. **Loan schedules** are generated on **disbursement**, not on loan creation
7. **Default GL account codes**: Cash = `1001`, FD Interest Payable = `2003`

---

## Loan Provisions
- `LoanProvisionService` + `loan_provisions` / `loan_provision_lines`. Tabs (General / Specific) shown on the Loans page via `loans/_tabs.blade.php`.
- **General**: rate (default 1%, setting `general_provision_rate`) × outstanding principal as at a date, **excluding Locked-Up Loans**. Locked-Up is judged **as at the date** (user decision 19/11/2026, both general and specific — `outstandingAsAt`): a loan locked up after the date (executed `loan_lockups.lockup_date` > date) is included as a normal loan, its arrears worked on the schedule from the lock-up snapshot (payments up to the lock-up only); a loan moved from Locked-Up to active after the date (`loan_activations.start_date` > date) is excluded. As-at outstanding = current `outstanding_principal` + `principal_paid` on repayments after the date (imported loans have no repayment history).
- Each run posts only the movement to bring GL **1110** to the required level: increase DR **5120** / CR 1110, decrease DR 1110 / CR 5120. One posted run per date; runs cannot be back-dated before the latest posted run.
- **Specific**: loans (excl. Locked-Up) in arrears as at the date — days since the oldest installment due and unpaid at that date (payments after the date are peeled back off the schedule). Bands as the old system's report (user decision 19/11/2026): **91–180 days → 25%**, **181–365 → 50%**, **over 365 → 100%** of outstanding principal. **Old arrears brought forward**: schedules rebuilt at the transfer lost the old due dates, so `loans.arrears_bf_since / _amount / _as_at` (from the old provision report: report date − TtlDays, Arrears) make `oldestArrearsDate` use the old start while principal + interest repaid after the report date is below that arrears amount (`arrearsBroughtForward`). Imported at Specific Provisions → **Old provision report** (`loan-provisions.import-arrears`, `ProvisionArrearsImportController`, `run loan provisions`): the old report **PDF** as exported (Access "ProvRptQ", read by `App\Support\PdfTextRows` — no package; its "Provion date" must equal the chosen date) or CSV member_id, loan_bal, arrears, days → preview compares every member (balance, days, specific) and lists loans on only one side → confirm; Clear all removes them. **"+ record as the specific provision"** (user decision 19/11/2026 — July as the old system reported it, continue from there): `setSpecificFromReport` records a specific run at the report date with the old report's per-loan figures (required = old SpecificProv total, 113,431,843 at 31/07/2026) and **no journal** — the old system already posted it (its July movement was 16,383,409 on 97,048,434) and it is inside the 1109 opening balance; later runs post the movement from it. Blocked while a specific run on/after that date is posted; **Remove** on the run page (`loan-provisions.remove-baseline`) while no later run exists. Posts DR **5119** / CR **1109**. Sized against the sum of previous specific runs' adjustments only — the old-system opening balance in 1109 (covers the Locked-Up book) is deliberately left untouched. Loans with a specific provision **stay in the general 1% base** (user decision).

## Day-based Loan Interest (Run Loans)
- `LoanInterestService`. On each due date Run Loans (`/loans/run`, preview = real run rolled back; POST `loans.run.process`) charges **outstanding principal × annual rate × days since last charge ÷ 365** onto outstanding interest (**no journal** — interest is booked to 4001 when recovered), then recovers the loan's **fixed installment** from the member's savings (interest first, then principal; interest above the installment is carried forward), dated the due date, limited to the savings balance on that date. **Minimum balance:** Run Loans keeps the product minimum balance unless the member's `clients.loan_recovery_uses_minimum` is on (switch on the Run Loans row / client edit form), then it may recover down to 0 (`withdraw(..., loanRecovery: true)`). Manual Recover from savings may always use the whole balance (staff choose the amount). **Recovery account:** `clients.loan_recovery_savings_account_id` (Run Loans row "Recover from" dropdown when the member has more than one active savings account, `clients.loan-recovery-account`, permission `repay loans`; also on the client edit form) — set = Run Loans recovers from **that account only** (e.g. Ordinary Savings, Interest Wallet never touched; if it is closed nothing is recovered, note "Chosen savings account is not active"); null = automatic, the active account with the most available (`LoanInterestService::savingsAccountFor`). Missed due dates are caught up in order; re-running a date never re-charges. **Overdue loans keep being charged**: once every installment is charged (past maturity) and principal is still owed, each run on the loan's due day charges principal × rate × days ÷ 365 since the last charge onto the final installment (`chargeOverdue`). Run Loans includes `active` and `defaulted` loans (Locked-Up excluded). `loan_interest_charges` is unique per (installment, period end).
- Loan fields: `interest_accrued_to` (NULL = not converted yet; converted on first run), `interest_carried`, `installment_amount`; `loan_schedules.interest_charged`. Uncharged installments hold **projected** interest that is not owed: `outstanding_interest = unpaid interest on charged installments + interest_carried`. Repayments on day-based loans pay charged installments, then carried interest, then principal ahead — never projected interest. Each charge is logged in `loan_interest_charges`.
- **Flat loans** (`interest_method = flat`, not Locked-Up — `Loan::isFlatInterest`): every installment is charged the same flat interest, **original principal × rate × months per installment ÷ 12** (`Loan::flatPeriodInterest`, `LoanInterestService::periodInterest`) instead of by days, in Run Loans charges and in projections, so installments stay equal (user decision 13/11/2026, applies to all running flat loans from their next charge). **Early settlement** on a flat loan charges one **full flat installment** for each period reached (installments due by the date and not charged + the period the date falls in), days only after the last installment (`settlementInterest`). Overdue interest after maturity and lock-up interest stay by days.
- New loans start day-based at disbursement (`initialiseNewLoan`). On conversion a loan always counts from the latest of disbursement / 31/07/2026 (`TRANSFER_DATE`) / an applied correction's as-at date, and every later installment is caught up by days. For loans that existed at the transfer, the loan's outstanding interest **is interest already charged at 31/07/2026** (not income — it becomes 4001 income only when recovered) and is carried into the first run (`interest_carried`); Correct Balance sets/overrides it. Loans disbursed after the transfer start with nothing owing. A repayment on a loan not yet converted converts it first, so repayments never pay pre-scheduled interest. Reconcile and repayment reversal respect these rules.
- **Early settlement** (repay form): principal + interest already charged and unpaid (incl. carried) + outstanding principal × rate × **days from the last charge to the payment date** ÷ 365 + penalty (`LoanInterestService::settlementQuote`, recalculated when the payment date changes). Paying it (`early_settlement=1`) first charges those days as carried interest (`chargeForSettlement`, logged in `loan_interest_charges`), then allocates; on close, projected interest on never-charged installments is cleared.
- Every Run Loans step is recorded in `loan_runs` (interest charge, repayment + journal, savings withdrawal + journal, and a raw-attribute snapshot of loan + schedule from before the step). **Undo** (`LoanInterestService::undo`, buttons on Run Loans: per step / all runs for a date) deletes all of it and restores the snapshot; newest first per loan, blocked if repayments or corrections changed since.
- **Reset repayments** (`/loans/reset`, `LoanResetService`, permission `correct loans`, typed RESET): from a date, deletes each loan's repayments + journals (+reversals), the savings withdrawals that funded them ("Loan repayment - LN-…") + journals (savings ledgers rebuilt), reversed/orphaned repayment and withdrawal journals, interest charges and run records; then resets the schedule to unpaid, principal = schedule principal, and re-converts day-based interest from the baseline. Loans with repayments before the date are skipped.
- **Recoveries from savings = two journals** (savings withdrawal "Loan repayment - LN-…" + loan repayment), linked by `loan_repayments.savings_transaction_id` (older rows paired by loan number + date + amount — `LoanRecoveryLinkService`). Deleting/reversing the **repayment** journal also deletes the funding withdrawal (row + journal, ledger rebuilt); deleting/reversing the **withdrawal** journal of a live repayment is blocked. A repayment can never exceed `LoanService::amountOwed()` (what allocation applies: principal + charged unpaid interest + carried + penalty; Locked-Up P+I) — checked on the repay form and Run Loans, and `processRepayment` throws if anything would be left unapplied; the repay form saves withdrawal + repayment in one DB transaction. Overpaid repayments from before (amount > principal+interest+penalty paid) are listed on the same page and corrected (repayment + its withdrawal row/journal lowered by the extra). Leftovers from before the fix: **Run Loans → Leftover recoveries** (`/loans/orphan-recoveries`, `correct loans`) lists withdrawals with no repayment and removes the ticked ones.
- Snapshots store **raw** attributes (`getAttributes()`): casting dates through JSON shifts them by the timezone.
- **Compare ids as integers** (`(int) $a === (int) $b`): the production DB driver returns foreign-key columns as strings (only primary keys are cast), so strict `===` on ids passes locally but fails in production.

## Loan Penalties
- Flat penalty per installment: the tier of the loan's installment **at disbursement** (`LoanService::penaltyFor` → `LoanCorrectionService::termsInstallment`: principal, rate, method, term), never the installment's current (grown) amount; falls back to the installment's total_due only when the terms give none. **Charged once and kept** (`loan_schedules.penalty_charged / penalty_paid / penalty_charged_on`, `LoanService::chargeLatePenalties`) when an installment is **not fully paid on its due date** (Run Loans recovery short — charged on the due date) or **paid after it** (any repayment dated after the due date charges every unpaid earlier installment first). It stays owed after the installment is paid. `penaltyBreakdown` = charged-unpaid + overdue-unpaid not yet charged (prospective); `calculatePenalty` = that + brought forward. **Past maturity:** a loan still owing principal after its last installment is penalised once per period — each due day after maturity (maturity + n × step), the days Run Loans charges overdue interest — when less than one installment (disbursement installment, `termsInstallment`) was paid in principal + interest since the previous due day (`LoanService::chargeOverduePeriodPenalty`, called in the Run Loans overdue step; amount added to the **last installment**'s `penalty_charged`; logged in `loan_overdue_penalties`, unique per loan + period; Run Loans undo deletes it via `loan_runs.overdue_penalty_id`). Charged penalties count even on pre-transfer installments. `penalty_source`: run / late / backfill / overdue. Catch-up for 31/07/2026 → go-live: `LoanPenaltyBackfillService` (`/loans/penalty-backfill`, URL only, `correct loans`) replays repayments over installments (oldest first; amounts on installments without a repayment count from the start; carried interest after the first post-transfer installment) and charges installments not fully paid by their due date, dated due+1; undo removes unpaid back-filled charges. It also back-fills overdue periods since the transfer for loans past maturity (`planOverdue`; source `backfill`; undo takes them back off the last installment, found by loan — schedule ids change on Run Loans undo). Paid last: brought forward first, then charged installments oldest first; reversal gives installment penalty back (charges stay); Run Loans undo restores from the snapshot; Reset repayments clears them. **Only installments due after the 31/07/2026 transfer count** — earlier ones belong to the old system. Paid last in a repayment (`penalty_paid`). **Penalty brought forward** (old system, owed at 31/07/2026, off the books — no journal): `loans.penalty_brought_forward` (still owed) / `penalty_bf_imported`, included in `calculatePenalty` (also Locked-Up loans), collected **before** newer penalties and credited to penalty income (4004) when paid; `loan_repayments.penalty_bf_paid` records the part paid (given back on reversal / Reset repayments; Run Loans undo restores it from the snapshot). Add / edit per loan: **Penalty b/f** button on the loan page (`loans/_penalty-bf`, `loans.penalty-bf`, `correct loans`; still owed = figure − already paid, can't go below paid; audit-logged). Closed loans still owing a penalty b/f accept repayments (`Loan::acceptsRepayment()`, "Collect Penalty"; stay closed; reversing a penalty-only repayment doesn't reopen them) and show on the report. Bulk import (no button, URL only): `PenaltyImportController` (`/loans/import-penalties`) — a member with no running loan gets it on their latest closed loan, or a closed penalty-only record `PEN-<member>` (Locked-Up product, principal 0, no journal) when no loan was transferred: CSV `loan_number` and/or `client_number`, `penalty` → preview → confirm; loans already imported are skipped. Report: Loan Reports → Loan Penalties (`loan-reports.penalties`, date range: incurred / paid / outstanding, Excel/PDF).

- **Penalty waivers** (user decision 01/12/2026): **Waive penalty** on the loan page (`loans/_penalty-waiver`, `LoanPenaltyWaiverController`, `LoanPenaltyWaiverService`, permission `correct loans`) forgives installment penalties (whole or part, per installment, with a reason). Installment penalty owed is **`penalty_charged − penalty_paid − penalty_waived`** everywhere (allocation, `penaltyBreakdown`, `Loan::penaltyStillOwed`, top-up, report, backfill undo) — use that in new code. A penalty not charged yet is charged on the waiver date and waived together, so `chargeLatePenalties` never charges it again. **No journal** (penalty is income only when paid). `loan_penalty_waivers` (lines: schedule id, installment, amount, charged_now); Undo restores (blocked once the schedule was rebuilt — correction / top-up / Run Loans undo); Run Loans undo is blocked across a later waiver; Reset repayments sets `penalty_waived` 0 and marks waivers `cleared`. Penalty b/f is changed with the Penalty b/f button, not waived here.

## Loan Balance Corrections
- "Correct Balance" pop-up on the loan page (`loans/_correction.blade.php`, permission `correct loans`), logic in `LoanCorrectionService`.
- Inputs: as-at date (default 31/07/2026 transfer date), correct outstanding principal and interest at that date. Interest field defaults to the current figure (current + interest repaid since); "use this" fills the loan-terms calculation.
- Rebuilds installments from the as-at date to the **existing maturity** on the loan's due-day pattern, rate and method; interest above the natural curve is arrears on installment 1. **Repayments after the as-at date are replayed** onto the new schedule (repayment records unchanged).
- Principal difference posts DR/CR the product receivable (fallback 1101) vs **3004 Opening Balance Equity** (or 3002), module `loan_correction`. Interest needs no journal (interest is recognised when received).
- Each correction stores a snapshot (loan figures, schedule, repayment ids) so Undo / journal reversal restores exactly.
- **Installment** (optional, `loan_corrections.installment_amount`, prefilled with the disbursement installment from the loan terms — `termsInstallment()`): every installment is that amount (interest by days, as-at interest first, then principal) and the **last installment takes the rest**; `convert()` uses it as the loan's `installment_amount`, so Run Loans recovers it and keeps charging interest after maturity. Blank = installment fitted to clear by maturity.
- **Term** (optional `term_months`, defaults to the loan's): a wrongly captured period (e.g. 6 instead of 8 months) — maturity becomes disbursement + term, the schedule is built to it on a copy of the loan in `build()`, and `apply()` saves `term_months` / `maturity_date` (both in the snapshot, so Undo restores them). Must be a whole number of repayment periods and end after the as-at date. The installment field follows `termsInstallment` for the new term until the user types their own.
- **Loan Interest Method Check** (Settings → `/settings/loan-interest-methods`): lists running loans set to Flat with flat vs reducing installment; switches ticked loans/products to reducing (method only — no balances or journals; audit-logged). A switched loan also moves to the matching product (same name apart from "(Flat)/(Reducing)", that method, same receivable/interest/penalty accounts — label only, no journal); the page also lists running loans whose method differs from their product's and moves them (`settings.loan-interest-methods.move`).

## Segments in the accounts
- A journal line counts under a segment (Income Statement / Balance Sheet segment filter) by `AccountingService::segmentsForLines`: **1. the line's member** (`client_id`), **2. the segment on the line** (`transaction_lines.segment_id`: manual journal, journal page "Save segment", Segment Check), **3. the member the journal is for** (client of the loan / savings / FD / share; for `groups` journals the group's `client_id`; otherwise, for a non-payroll journal whose tagged lines are all **one member**, that member — e.g. a manual account closure's fee lines), **4. the account's default segment** (`accounts.segment_id`, Chart of Accounts form). A member with no segment falls through to the next rule. **Payroll** posts gross pay / employer NSSF / transport / lunch **per employee** tagged to the staff member's client (`PayrollController::buildJournal`; liabilities stay pooled). **Income / expense accounts with no default segment were set to KDF** (user decision 16/12/2026 — staff re-tag on Segment Check); migration `2026_12_16_000002` also split earlier payroll journals by employee. Savings interest runs post the **expense per member** (`client_id` on each 5001 line; migration `2026_12_16_000001` split the single pooled line of earlier runs from `savings_interest_run_lines`).
- **Loan provision journals are split by segment** (`LoanProvisionService::segmentSplit` / `segmentJournalLines`, user decision 18/12/2026): one expense + provision line pair per segment, tagged `segment_id`; per segment = required on its members' loans in this run − in the previous posted run of the type (first run: movement shared by each segment's share of required); remainder / members with no segment → KDF, so the total = the run's adjustment. Migration `2026_12_18_000001` split earlier runs' journals (figures unchanged). Journal reversals keep each line's `client_id` / `segment_id`.
- Accounting → **Segment Check** (`segments.check`, `view transactions`): income & expense lines in no segment **or only on their account's default segment** (e.g. the KDF default — `segmentsForLines($lines, false)` = without account defaults; tagging the line moves it off the list) for a period, by account (click to filter, `account_id`) (link to set the account's segment) and line by line with bulk tagging (`segments.assign`, `create transactions`; only lines not tied to a member; tag only — no amounts or sub-ledgers change; audit-logged).

## Running Interest (savings interest runs)
- Accounting → Running Interest (`/savings-interest`, `SavingsInterestController`, `SavingsInterestRunService`, permission **`run savings interest`**). Tabs per savings product + **Groups**: every non-pooled group's active members earn one rate (setting `group_interest_rate`, default **7% p.a.**, editable on the tab) on their **month-end balance** (whole balance, no threshold, ÷ 12); month-end balance = current balance − movements after that date. Preview → Run (`savings-interest.groups.run`, last day of a month only, re-checks the total) posts one `groups` journal per group (DR 5010 / CR group liability) + `group_transactions` type `interest` with notes "Month-end interest …" (`GroupService::monthEndInterest/runMonthEndInterest`); groups already run for that month end are skipped. Undo (latest month end) deletes the journals + rows and takes the interest back off member balances.
- **Group interest brought forward** (`/savings-interest/groups/brought-forward`, `GroupInterestBroughtForwardController` / `GroupInterestBroughtForwardService`, link on the Groups tab): the transfer brought group balances across **without** the interest earned 1 Jan – 31 Jul 2026 (it sits in **2016 Group Interest Payable**, 2,814,795 at 31/07/2026). Upload the old **Group Detailed Report** PDF (one group per file; `PdfTextRows`; member header row = code + name, then date row + amounts row with running balance; interest = lines whose details contain "interest" dated 2026-01-01..2026-07-31) or CSV `name, interest` (+ `code`, `old_balance`). Members matched by name within the group (word order ignored; transfer JSON codes as fallback); group guessed from the names. Amount per member: **to the old 31/07 balance** (default; old balance − balance here at 31/07) or the interest lines; mismatches flagged. Posts one `groups` journal per group dated 31/07/2026 **DR 2016 / CR group liability** + `group_transactions` type `interest` notes "Interest brought forward to 31/07/2026 …"; members already done are skipped. Undo per group (or reverse the journal).
- **Group withdrawal fee** (user decision 16/12/2026, as the old system: 5,000 per member withdrawal): withdraw form field "Withdrawal fee per member" (default setting `group_withdrawal_fee`, 5,000; 0 = none), all three modes; fee lines in the same journal **DR group liability / CR 4006 Withdrawal Fee Income** + a separate `group_transactions` withdrawal row notes "Withdrawal fee". **Charge withdrawal fee** on the member statement (`groups.members.withdrawal-fee`, `GroupService::chargeWithdrawalFee`) posts a fee on its own (missed fees; may go below 0).
- Day by day on each day's closing balance, from the day after `savings_accounts.last_interest_date` (or first transaction) to the run date, annual rate ÷ 365. `savings_products.interest_run_method`: **`bands`** = whole balance at the rate of the highest band reached (`interest_bands`; Interest Wallet: **10% from 5M, 7% from 1.5M, nothing below**) | **`tiers`** = org-wide `savings_interest_tiers` (Ordinary Savings) — **month-end balances only, not daily**: the old system's method: at each month end, **(balance − interest credited this calendar year) × the rate of the tier that amount falls in ÷ 12, rounded down** (no base, no 500k deduction; 899,228 → 4% → 2,997). Interest is credited to the statement each run (DR expense / CR liability, like other products) and earns from the next 1 January. Runs before 11/11/2026 accrued to **2006 Savings Interest Payable** instead, and the import left each member's 2026 "Save Int" there: **Put on statements** (banner on the tab, `savings-interest.to-statements`, `postAccruedToStatements`) moves run lines inside their own journal (2006 line → liability + statement row) and posts the Save Int as "Interest brought forward to 31/07/2026" (module `savings`, dated 31/07/2026). `savings_interest_tiers.base_interest` exists but is unused. **Balance cards** (account page, statement, PDF, savings list/Excel): Including Interest = balance; Excluding Interest = balance − interest credited this calendar year (`SavingsService::interestThisYear`, type `interest` rows from 1 Jan) — the amount that earns interest. Accounts with a special rate stay daily. `savings_accounts.interest_rate_override` = special rate for one account (the exceptions). First run only: optional "Count from" date.
- Preview (nothing saved, Excel) → Run (re-checks the previewed total) → one journal **DR interest expense (product's, fallback 5001) / CR product liability** per member line tagged `client_id`, module **`savings_interest`**; one `savings_transactions` row type `interest` per account (`transaction_id`), `last_interest_date` = run date; `savings_interest_runs` / `_lines` (report: screen, Excel, PDF).
- **Undo deletes** (not reverses) the journal + statement rows and restores `last_interest_date`; latest run per product only. Reversing/deleting the journal from Journal Entries is blocked (must use Undo).
- Note: the older per-account `SavingsService::postInterest` books via `deposit()` (DR Cash) — don't use it for interest.

## Overdraft Charges
- `OverdraftService` + `overdraft_charges` / `overdraft_fee_recognitions`; settings at **Settings → Overdraft Charges** (`/settings/overdraft`, `OverdraftController`, `manage settings`): `overdraft_charge_rate` (default **1%**), `overdraft_charge_minimum` (default 0), `overdraft_accrued_account` (created by the migration as **"Accrued Overdraft Fees"**, liability, first free code from 2016 — **2017** where 2016 = Group Interest Payable), `overdraft_income_account` (**4111** Overdraft Income).
- **Month-end run** (user decision 14/11/2026 — not at withdrawal): **Accounting → Overdraft Charges** (`/overdraft-charges`, `OverdraftRunController`, permission `run savings interest`; `overdraft_runs`, `overdraft_charges.overdraft_run_id`). Pick a month end (last day of a month that has passed, period open); every non-closed account **negative at that date** (`overdrawnAt`: SQL sum of statement rows to the date, withdrawals out) is listed with rate % of the negative balance (at least the minimum); rate and minimum editable for the run, each amount editable, untick to skip. Run posts per account **DR member savings / CR accrued overdraft fees**, module **`overdraft_charge`**, statement line `withdrawal` "Overdraft charge Oct 2026 (1% of … overdrawn)" dated the month end (must be type withdrawal — `recalculateLedger` treats every non-withdrawal row as a credit). Once per account per month (`chargedInMonth`). **Undo** = latest applied run (reverses journals, deletes statement lines + charges), blocked once any of its charges was paid. Only the part below 0 counts. **Charges are whole numbers** (suggested, typed and minimum all rounded to 0 dp; pages show no decimals).
- **Income when the member pays:** `SavingsTransaction::created` — a deposit or incoming transfer into an account with accrued charges (charged on or before the payment date) recognises them oldest first up to the amount paid: **DR accrued / CR 4111**, module **`overdraft_fee`** (allocations stored). Deleting that payment row (journal reversal/delete) reverses the recognition (`paymentRemoved`); reversing an `overdraft_fee` journal gives the amounts back to the charges; reversing an `overdraft_charge` journal removes the statement line + charge, **blocked once any of it was recognised**.

## Member Account Closure
- **Close Account** on the client page (`clients/_close`, `MemberClosureController`, permission **`withdraw savings`**) → `MemberClosureService`: pop-up shows every open savings account's balance (+ loans, FDs, shares for information), fee editable. One journal, module **`member_closure`**. Accounts in credit: DR savings liability / CR **account closure fee** (setting `account_closure_fee`, default **30,000, includes the withdrawal fee** → `account_closure_fee_account`, **4104 Account Close Fee**) / CR the chosen payment-source account (the rest, paid out). **If the savings are less than the fee, everything goes to the closure fee** (nothing paid out). No annual contribution (user decision). Fee from the largest balance first. **Overdrawn accounts are written off**: DR **5122 Overdrawn Savings Write-Off** (setting `overdrawn_writeoff_account`) / CR savings liability, statement line deposit "Overdrawn balance written off" (excluded from overdraft fee recognition — `OverdraftService::isPayment`); unpaid overdraft charges inside it are cleared DR accrued overdraft fees / CR 5122 and marked fully recognised (snapshot restores them). Accounts end at 0 and are **closed**; client → `inactive` + `clients.closed_at`. Blocked by running/pending loans (incl. Locked-Up), open FDs or transactions after the date. Shares untouched. `member_closures` keeps a snapshot; **Reopen account** (banner on the client page) or reversing the journal restores accounts, balances, charges and status. Defaults at Settings → Account Closure (`settings.account-closure`, `manage settings`).

## Savings Opening Balance Import
- `SavingsOpeningImportController` (`/savings/import-opening`, permission `create savings`): CSV `client_number, name, balance` → preview → confirm, for a chosen product, as-at date and offset account (default **3004** Opening Balance Equity).
- Per member: opens the product account (or uses their existing active one), posts one `savings` journal — positive DR offset / CR product liability, negative the reverse (account starts overdrawn) — and a `savings_transactions` row described **"Opening balance"** with `transaction_id`, so reversing the journal unwinds the statement. Accounts that already have an "Opening balance" row are skipped (safe to re-run).

- **Opening balance check** (`/savings/opening-check`, super admin, `OpeningBalanceCheckController`): the transfer's opening rows ("Opening balance…", no `transaction_id`) and their journals ("Opening balance (31/07/2026 statement) - savings SA-…") were imported unlinked, so deleting the journal left the row. **Link all** sets `transaction_id` where account number + amount match (journal not linked to another row) — afterwards a journal delete/reversal removes the row; leftover rows whose journal no longer exists are listed with **Remove** (row deleted, ledger rebuilt; audit-logged).

## Locked-Up Loan Import
- `LockedUpLoanImportController` (`/loans/import-locked-up`, permission `create loans`, button on the Locked-Up tab): CSV `client_number, principal, interest` (+ optional `name`, `loan_number`, default `LU-<member code>`) → preview → confirm, for an as-at date and offset account (default **3004**).
- Creates each loan like the existing Locked-Up book (product "Locked-Up Loans", status `defaulted`, rate 0, no schedule). Principal posts DR product receivable (**1104**) / CR offset, module **`loan_transfer`** (`reverseLoanTransferImpact` deletes the loan; blocked once it has recoveries). Interest is recorded on the loan with no journal; when recovered it is credited to the product's interest income account (**4001** — repayments fall back to 4001/4004 if a product points interest/penalty at a non-income account). A member already holding a Locked-Up loan dated the as-at date is skipped (safe to re-run).

## AI Assistant (floating "Ask" button)
- `AiAssistantService` + `AiAssistantController`, partial `partials/ai-assistant` (in `layouts/app` when setting `ai_enabled` and permission **`use ai assistant`** — granted to super_admin/admin/ceo_manager/credit_manager). Settings → AI Assistant (`/settings/ai`): provider preset, base URL, model, API key (**encrypted** with `Crypt`), questions per user per day (`ai_daily_limit`), Test connection.
- Any **OpenAI-compatible** chat-completions provider (Groq free tier default, Gemini, OpenRouter, Mistral, Ollama) via Guzzle; tool-calling loop (max 6 steps). Tools are **read-only** and offered only for what the user's permissions allow: savings_summary, top_savers, loans_to_watch (installments after 31/07/2026), loan_portfolio (PAR), loan_activity, fixed_deposits_maturing, find_member, member_profile.
- **Privacy:** tools return **member numbers only**; `render()` swaps numbers back to "Name (number)" links server-side, so names/phones/emails never reach the provider. Session keeps the last turns (numbers only) for follow-ups; each question is audit-logged; route throttle 20/min.

## Installable App & Fingerprint Sign-in
- PWA: `AppInstallController` (`/manifest.webmanifest`, `/app-icon/{size}.png` — org logo from Settings centred on navy, initials fallback), `public/sw.js` (pass-through, **no caching**), head tags in `partials/pwa-head`. `/install` (QR target) = one-tap install page; "Install app / QR code" pop-up `partials/install-app`.
- Fingerprint sign-in = passkeys (WebAuthn) **without external packages** (vendor is uploaded by hand): `WebAuthnService` + `CborDecoder`, table `webauthn_credentials` (PEM public key, COSE alg ES256/RS256, sign counter). Checks: one-time session challenge, origin/RP ID = request host (https), UP+UV flags, OpenSSL signature, counter. Users manage devices at `/security/fingerprint`; login button shows on devices enrolled (localStorage `fp_enrolled`); phones/installed app get an "Enable fingerprint" prompt after login (`partials/fingerprint-prompt`).

## Loan Lock-Up (four-eyes)
- "Lock up loan" on a normal loan (permission **`initiate loan lockup`**, granted by migration to roles that can create loans + super_admin/ceo_manager/credit_manager) creates a `loan_lockups` request (date, reason). `LoanLockupService`: needs **one approval per approver role** (setting `lockup_approver_roles`, default `ceo_manager,credit_manager`) from **different people, never the initiator**; any approver can reject, the initiator can withdraw. The last approval executes: interest charged by days to the lock-up date (`chargeForSettlement`, kept as interest owed), principal DR Locked-Up receivable (1104) / CR product receivable (module **`loan_lockup`**), schedule removed, loan → Locked-Up (rate 0, `defaulted`). Raw snapshot kept; Undo (loan page, `correct loans`) or reversing the journal restores it — blocked once recoveries exist or it was moved back to active. Pending requests: **Lock-up Approvals** page (`/loans/lockups`). Each approver is notified of requests waiting for **them** (`rolesUserCanApprove`): red shield bell in the topbar (approve / review from the list), red sidebar + phone "More" badge, banner on the dashboard; pending list is part of the cached `nav_counts` (cleared when a lock-up is saved). **Emails (manual only — nothing is sent automatically):** the approvals page has **Remind** per request and **Remind all approvers**, **super admin only** (`role:super_admin`), emailing every approver still to act (`LoanLockupService::remindApprovers`, `LockupApprovalMail`, `emails/lockup-approval`) (at most once per 30 min per request, `loan_lockups.reminded_at`; audit-logged). Run Loans undo is blocked across a later lock-up.

## Locked-Up Interest Charges (manual)
- **Charge interest** on a Locked-Up loan (`loans/_locked-up-interest`, `LockedUpInterestController`, permission `correct loans`) → `LockedUpInterestService::charge`: amount = principal × rate % p.a. × days ÷ 365 for a from → charge-date period (or typed), added to `loans.outstanding_interest` with **no journal** (income 4001 when recovered). Rows in `locked_up_interest_charges` (charge_date, from_date, days, principal, rate, amount, interest_before, repayment_ids) show as "Interest charged" on the loan page, statement (`loans/_statement-body`, `pdf/loan-statement`) and member portal. Periods cannot overlap the last charge. **Undo** = newest charge only, blocked once recoveries changed or a later correction / move to active exists; correction and lock-up undo are blocked once a charge was added after them (`chargedSince`). Don't charge Locked-Up interest by manual journal — it never reaches the loan.

## Loan Write-Offs (Locked-Up loans)
- **Write off** on a Locked-Up loan (`loans/_write-off`, `LoanWriteOffController`, permission **`write off loans`** — super_admin/ceo_manager/credit_manager via migration) → `LoanWriteOffService`: one journal, module **`loan_writeoff`**, lines tagged to the member: principal **DR 5121 Bad Loan Write-Off / CR product receivable (1104)**; interest **DR 1106 Accrued Interest / CR 1112 Locked-Up Loans Interest Receivable** (accounts in settings `loan_writeoff_expense_account` / `_interest_debit_account` / `_interest_credit_account`, editable on the Written Off tab). Whole balance only: outstanding principal + **interest already charged and unpaid as at the write-off date** (user decision; date can't be before the last recovery or the last Locked-Up interest charge); penalty b/f cleared with no journal. Loan → status **`written_off`** (enum value added), outstanding principal/interest/penalty 0 — no recoveries, interest charges or move to active. Only Locked-Up loans (`defaulted`); normal loans must be locked up first. `loan_writeoffs` keeps a snapshot; **Undo** (banner on the loan page) or reversing/deleting the journal restores the loan (blocked if recoveries changed). Loans page tab **Written Off** (`/loans/written-off`, `loans.write-offs`).
- **Bad debts recovered** (`LoanWriteOffService::recover`, "Record bad debt recovery" in the written-off banner, `loans/_bad-debt-recovery`, permission `repay loans`; undo `correct loans`): **DR payment-source account or member savings liability (+ linked withdrawal row "Bad debt recovered - LN-…", ledger rebuilt) / CR 4116 Bad Debts Recovered** (setting `bad_debts_recovered_account`, created by migration), module **`loan_writeoff_recovery`**, `loan_writeoff_recoveries`. Loan stays written off; total recoveries capped at principal + interest + penalty written off. Undo or journal reversal removes the recovery (savings row restored); write-off undo is blocked while recoveries exist.

## Loan Top-Ups
- **Top up loan** on a running (non-Locked-Up) loan (`loans/_topup`, `LoanTopUpController`, permission **`disburse loans`**; undo `correct loans`; preview = real top-up rolled back) → `LoanTopUpService`: (1) brings the loan to the top-up date on its old terms — `chargeLatePenalties`, then `chargeForSettlement` (interest by days, old rate); (2) journal **DR product receivable (fallback 1101) / CR payout** — a payment-source account or the member's savings liability (+ linked `savings_transactions` deposit "Loan top-up - LN-…", ledger rebuilt), module **`loan_topup`**. **Fees as for a new loan, on the top-up amount** (application = amount, default 50,000; management / insurance = %, default 1.5%; each from loan or savings): fees from the loan are credited in the same journal (4011 / 4009 / 2010) and reduce the payout (`net_payout`); fees from savings post a second `loan_topup` journal DR savings liability / CR fee accounts + a withdrawal row "Loan top-up fees - LN-…" (`fee_transaction_id`, `fee_savings_transaction_id`). Reversing either journal undoes the whole top-up (`undo($topUp, false, $reversingTxId)` reverses the other one); (3) loan restarts on the top-up date: `principal` = outstanding principal + top-up, new rate / method / term, `disbursement_date` = top-up date, schedule via `LoanCorrectionService::apply` (as-at = top-up date, interest owed carried, optional fixed installment, no journal); unpaid charged penalties move to installment 1 (`penalty_source` = topup). Recorded in `loan_topups` with a raw snapshot (loan, schedules, repayment ids, interest-charge ids, last run id). **Undo** (latest top-up; or reversing/deleting the journal) restores the loan + schedule exactly, deletes the savings row, reverses the journal — blocked once repayments, Run Loans steps, a later correction / top-up / lock-up exist, or the member has spent the savings payout. The inner correction can't be undone on its own (`LoanController::undoCorrection`).

- **Back-dated loans** (user decision 16/11/2026, for a top-up dated before go-live): `loans.backdated_interest` = 1 → `LoanInterestService::transferDateFor($loan)` returns no cut-off, so conversion, late / overdue penalties and Reset repayments count from the loan's own start instead of 31/07/2026. Switched on the loan page (banner above Top-ups, shown when the latest top-up is dated before 31/07/2026; `loans.backdated-interest`, `correct loans`) → `setBackdated`: rebuilds day-based interest from the latest correction / top-up as-at date (interest owed = its `new_interest`, equal installments); blocked once Run Loans steps or repayments exist since that date. Use `transferDateFor`, not `TRANSFER_DATE`, in new per-loan logic.

## Locked-Up → Active Loans
- "Move to active loans" on a Locked-Up loan (`loans/_activate`, permission `correct loans`, preview = real run rolled back) → `LockedUpActivationService`: posts DR new product receivable / CR Locked-Up receivable (1104) for the outstanding principal (module **`loan_activation`**, dated the start date); loan takes the product, rate, method, term; `disbursement_date` = start date (installments on that day), `principal` = outstanding principal, status `active`; schedule + day-based interest via `LoanCorrectionService::apply` (as-at = start date, current principal/interest, optional fixed installment, no journal). Recorded in `loan_activations` with a raw snapshot; Undo (loan page) or reversing the journal restores the Locked-Up loan — blocked once Run Loans steps, repayments or a later correction exist.

## Investment Placements (e.g. Venture Capital Studio)
- Built on fixed deposits. `fixed_deposit_products.rate_basis` (`annual` | `monthly` — rates typed/shown per month, **stored as % p.a. ×12** so P × R × T is unchanged; `FixedDepositProduct::rateLabel()/toAnnualRate()`), `accrual_method` (`prorata` default | `anniversary`), `asset_class` (certificate).
- Anniversary products: `FixedDepositService::accrueAnniversaries` books one month's interest (interest_amount ÷ term, last month takes rounding) on each monthly anniversary of the value date, journal dated the anniversary, DR expense (fallback 5002) / CR 2003. Scheduler: `eltech:accrue-fd-interest --method=anniversary` daily, `--method=prorata` monthly on the 1st. `FixedDeposit::monthlySchedule()` drives the deposit page's monthly statement, and the Monthly Statement PDF. Certificates for every product use `pdf/fd-certificate` (titled "Investment Placement Certificate" for monthly-rate / anniversary products, rate shown in the product units; navy logo band, rubber stamp from `AppSupportRubberStamp` — Settings → Official Stamp — no signature lines; date of issue / stamp date chosen when downloading).

## Fixed Deposit Rate Correction
- **Correct rate** on the deposit page (`fixed-deposits.correct-rate`, permission `mature fixed-deposits`, `FixedDepositService::correctRate`): recalculates `interest_amount` / `maturity_amount` with the deposit's term and compounding (monthly-rate products: rate entered per month). Running/matured: figures only. **Closed and paid out to savings** (row "Fixed deposit maturity - FD-…"): the difference is paid into / taken back from that savings account — DR FD interest expense (product's, fallback 5002) / CR savings liability (or reverse), module `savings`, dated the payout date if its period is open (else today), with a linked statement row; refused for deposits closed another way. Audit-logged.

## Change Payment Account (posted journals)
- Loan / savings / FD journals can't go through the journal editor (it would rebuild sub-ledgers), so money paid out of or into the wrong cash / bank / mobile money account is fixed with `PaymentAccountChangeService`: only the line's `account_id` changes (payment accounts = `is_payment_source` or 1001), amounts and members' records untouched; `loan_repayments` / `savings_transactions` (same journal) and the journal's `fixed_deposits.payment_source_account_id` move with it. Blocked for reversed / reversal journals and closed periods; audit-logged. Per line on the journal page ("Change account", `transactions.payment-account.line`), many at once at Accounting → **Change Payment Account** (`/transactions/payment-account`, filter by current account / kind — loan disbursements by default / dates / search; `create transactions`).

## Journal Entry — Client Sub-Ledger Rule (CRITICAL)

When a manual journal entry line has a `client_id` attached (`transaction_lines.client_id`), the system **must also update the corresponding sub-ledger record** for that client. GL posting alone is not sufficient — the member's individual account balance and transaction history must stay in sync.

### Rules by account type:

| GL Account Type | Sub-ledger to update | How to detect |
|---|---|---|
| Savings liability account | `savings_accounts.balance` + insert `savings_transactions` row | Account linked to a `SavingsProduct` via `savings_liability_account_id` |
| Loan receivable account | `loans.outstanding_principal` | Account linked to a loan product receivable |
| Fixed deposit account | `fixed_deposits` balance | Account linked to an FD product |
| Share capital account | `member_shares.amount_paid` + insert `share_transactions` row | Account code `3001` or share capital accounts |
| Membership fee income | `clients.membership_fee_paid` + `membership_fee_status` | Account code `4008` or membership fee income accounts |

### Implementation (TransactionController — automatic)
- After `AccountingService::post()`, `syncSubLedgersFromLines()` runs on the request lines (each line may include `client_id`, persisted on `transaction_lines`).
- **Savings**: account matches a `SavingsProduct.savings_liability_account_id`, or legacy codes `2001` / `2005` → first matching active `savings_accounts` row for that client; credit = deposit, debit = withdrawal; always creates `savings_transactions` with `transaction_id`.
- **Fixed deposits**: account matches `FixedDepositProduct.deposit_liability_account_id` → most recent **active** `fixed_deposits` for that client/product family; credit increases `principal`, debit decreases it (manual corrections; does not recalc maturity figures).
- **Loans**: **credit** to `LoanProduct.receivable_account_id` or legacy `1101`–`1103` → reduces `outstanding_principal` on the latest active/defaulted loan for that client (matching product when linked).
- **Shares**: account code `3001` → updates `member_shares` (unpaid/partial row) and `share_transactions` with `journal_transaction_id`.
- **Membership fee**: account code `4008` (credit) → updates `clients.membership_fee_paid` / `membership_fee_status`.
- **Reversal / delete** (`module = manual`): `reverseManualSubLedgers()` reverses savings rows by `transaction_id`, share rows by `journal_transaction_id`, loan principal, FD `principal`, and membership fee paid, using the original lines.

### Key principle:
> A journal line tagged to a client is a **claim** that the client's sub-ledger is affected. Never post to a member-linked GL account without also updating the member's individual balance and statement. The GL and sub-ledger must always agree.

---

## Journal reversal & delete — sub-ledgers (CRITICAL)

**Reversing or permanently deleting** a journal entry must unwind **both** the GL and any linked **member sub-ledgers** (savings statements, loan repayment records, FD side effects, etc.). Only adjusting `transaction_lines` is not enough.

`TransactionController::reverse()` and `destroy()` call `reverseModuleImpact()` which dispatches on `transactions.module`:

| Module | Handler | What gets reversed |
|--------|---------|-------------------|
| `savings` | `reverseSavingsImpact` | All `savings_transactions` with `transaction_id` = this journal; savings `balance` rolled back |
| `payroll` | `reversePayrollImpact` | Same as savings (salary deposits are linked to the payroll journal); **`payroll_runs`** set back to **`draft`** and `processed_at` / `processed_by` cleared |
| `loan` | `reverseLoanImpact` | **`reverseSavingsImpact`** first (covers fees deducted from savings when `transaction_id` is set on those rows). If description is **loan repayment**: `loan_repayments`, schedule lines, outstanding. If **loan disbursement**: schedules deleted, loan reset to **`pending`**, disbursement/maturity cleared, outstanding zeroed — **blocked** (reverse or destroy) if any repayments exist. |
| `member_share` | `reverseMemberShareImpact` | **`reverseSavingsImpact`**, then each **`share_transactions`** row with `journal_transaction_id` = this journal (payment / revaluation / liquidation unwound; row deleted). Revaluations store **`amount_paid_before`** on `share_transactions` for accurate rollback. |
| `fixed_deposit` | `reverseFixedDepositImpact` | Placement-from-savings / creation: restore savings, **soft-delete** FD if still active. Interest accrual / early-break interest reversal: adjust **`accrued_interest`** using FD payable **2003** lines. Maturity / early-break principal-to-savings: reverse linked **`savings_transactions`**, reopen FD (`active`, clear `closed_date`). |
| `groups` | `reverseGroupTransactionImpact` | `group_transactions` + any linked savings rows |
| `manual` | `reverseManualSubLedgers` | Auto-detected manual journal sub-ledgers (savings, shares, loans, FD principal, membership fee) |
| `client` | `reverseMembershipFeeImpact` | Membership fee paid on client (when description matches fee flow) |
| `loan_provision` | `reverseLoanProvisionImpact` | Marks the `loan_provisions` run `reversed` (GL unwound by the reversal entry) |
| `loan_correction` | `reverseLoanCorrectionImpact` | Restores the loan + schedule from the `loan_corrections.snapshot` (blocked if repayments were added/removed since, or a later correction exists) |

**Payroll journal** (`PayrollController::buildJournal`, shared by the pre-process preview and the posting): DR **5003** Staff Salaries / **5103** Agency Commissions (gross, by employee `pay_type`), DR **5104** NSSF Expense (10%), DR **5110** Local Travel (transport); CR **2011** NSSF Liability (5% + 10%), CR **2012** PAYE Liability, CR **4007** Other Income (lunch), CR Staff Savings (deposited into the savings account set in setting `payroll_staff_savings_account`, default `SA-SK00037` "Staff Saving Account" — one `savings_transactions` row per employee, linked via `transaction_id`), CR each employee's savings liability (net pay). Net = Gross − PAYE − NSSF 5% − Lunch − Staff Savings + Transport. PAYE/NSSF are editable per employee (blank = statutory calc).

**Payroll implementation rule:** `PayrollController::process` posts the GL journal **first**, then creates each salary **`savings_transactions`** row with **`transaction_id`** pointing at that journal so payroll reversals update **client savings statements and balances**.

**Loan fees from savings:** `LoanService` posts the fee journal then sets **`savings_transactions.transaction_id`** (and reference) on the withdrawal row so reversal unwinds the savings statement.

**Legacy rows** (e.g. savings/share/loan journals created before `transaction_id` / `journal_transaction_id` / `amount_paid_before` were populated) may not fully unwind automatically; fix data manually or post correcting entries.

---

## Modules & Routes

| Module | Route Prefix | Controller |
|--------|-------------|------------|
| Dashboard | `/dashboard` | `DashboardController` |
| Clients | `/clients` | `ClientController` |
| Chart of Accounts | `/accounts` | `AccountController` |
| Journal Entries | `/transactions` | `TransactionController` |
| Loan Products | `/loan-products` | `LoanProductController` |
| Loans | `/loans` | `LoanController` |
| Loan Provisions | `/loan-provisions` | `LoanProvisionController` |
| Savings Products | `/savings-products` | `SavingsProductController` |
| Savings Accounts | `/savings` | `SavingsAccountController` |
| FD Products | `/fd-products` | `FixedDepositProductController` |
| Fixed Deposits | `/fixed-deposits` | `FixedDepositController` |
| Reports | `/reports` | `ReportController` |
| Quick Teller | `/teller` | `TellerController` |
| Employees | `/employees` | `EmployeeController` |
| Payroll | `/payroll` | `PayrollController` |
| Users | `/users` | `UserController` |
| Branches | `/branches` | `BranchController` |
| Settings | `/settings` | `SettingsController` |
| Audit Logs | `/audit` | `AuditLogController` |

---

## Access Control
- Uses **Spatie Laravel Permission** (`spatie/laravel-permission ^6.24`)
- All protected routes use permission middleware
- Roles/permissions seeded via `database/seeders/RolesAndPermissionsSeeder.php`
- When adding new routes, add matching permissions in the seeder

---

## UI Conventions
- **Bootstrap 5.3.2** via CDN — no npm or Vite build steps required
- **Bootstrap Icons** for all icons
- **Tom Select 2.3.1** for searchable dropdowns
- Layout: sidebar + topbar, org name pulled from `SystemSetting`
- PDF generation: `barryvdh/laravel-dompdf ^2.2` (templates in `resources/views/pdf/`)

---

## Adding a New Module (checklist)
1. Create migration + model (`app/Models/`)
2. Create service in `app/Services/` for business logic
3. Create controller in `app/Http/Controllers/`
4. Add resource routes in `routes/web.php` with permission middleware
5. Create Blade views in `resources/views/{module}/`
6. Add permissions to `RolesAndPermissionsSeeder.php`
7. For financial operations: use `AccountingService` for all GL postings

---

## Database
- **Engine**: MySQL
- **Database**: `eltech_finance`
- **Host**: `127.0.0.1:3306`
- **25+ migrations** covering all modules
- Chart of accounts has **45 seeded accounts** across Assets, Liabilities, Equity, Income, Expenses

---

## Dependencies
- `laravel/framework ^9.19`
- `spatie/laravel-permission ^6.24` — RBAC
- `barryvdh/laravel-dompdf ^2.2` — PDF reports
- `guzzlehttp/guzzle ^7.2` — HTTP client
