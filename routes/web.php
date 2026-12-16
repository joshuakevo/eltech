<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\ClientClosureController;
use App\Http\Controllers\ClientSegmentController;
use App\Http\Controllers\CloseAccountsController;
use App\Http\Controllers\LoanPenaltyTierController;
use App\Http\Controllers\SavingsInterestTierController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\CrmClientController;
use App\Http\Controllers\CrmDashboardController;
use App\Http\Controllers\MemberShareController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FixedDepositController;
use App\Http\Controllers\FixedDepositProductController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\LoanProductController;
use App\Http\Controllers\LoanProvisionController;
use App\Http\Controllers\LoanReportController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SavingsAccountController;
use App\Http\Controllers\SavingsProductController;
use App\Http\Controllers\SendSmsController;
use App\Http\Controllers\SmsSubscriptionController;
use App\Http\Controllers\SendStatementController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TellerController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\FinancialPeriodController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\GroupPortalController;
use App\Http\Controllers\ClientPortalController;
use App\Http\Controllers\MarzPayWebhookController;
use App\Http\Controllers\MobileMoneyController;
use Illuminate\Support\Facades\Route;

// ── Authentication (public) ───────────────────────────────────────
Route::get('login', [LoginController::class, 'showLogin'])->name('login');
Route::view('install', 'auth.install')->name('app.install');
Route::get('manifest.webmanifest', [\App\Http\Controllers\AppInstallController::class, 'manifest'])->name('app.manifest');
Route::get('app-icon/{size}.png', [\App\Http\Controllers\AppInstallController::class, 'icon'])->whereNumber('size')->name('app.icon');
Route::post('login', [LoginController::class, 'login']);
Route::post('logout', [LoginController::class, 'logout'])->name('logout');
Route::post('login/fingerprint/options', [LoginController::class, 'fingerprintOptions'])->middleware('throttle:20,1')->name('login.fingerprint.options');
Route::post('login/fingerprint', [LoginController::class, 'fingerprintLogin'])->middleware('throttle:10,1')->name('login.fingerprint');

// ── Password reset ────────────────────────────────────────────────
Route::get('password/reset', [ForgotPasswordController::class, 'showLinkRequestForm'])->name('password.request');
Route::post('password/email', [ForgotPasswordController::class, 'sendResetLinkEmail'])->name('password.email');
Route::get('password/reset/{token}', [ResetPasswordController::class, 'showResetForm'])->name('password.reset');
Route::post('password/reset', [ResetPasswordController::class, 'reset'])->name('password.update');

// ── MarzPay webhook (public, server-to-server, no auth/CSRF) ──────
Route::post('marzpay/webhook', [MarzPayWebhookController::class, 'handle'])->name('marzpay.webhook');

// ── Investor portal demo (public, sample data only — nothing read from / written to the books) ──
Route::prefix('demo/investor')->name('demo.investor')->middleware('throttle:60,1')
    ->controller(\App\Http\Controllers\DemoPortalController::class)->group(function () {
        Route::get('/', 'overview');
        Route::get('statements', 'statements')->name('.statements');
        Route::get('savings', 'savingsStatement')->name('.savings');
        Route::get('investments/{id}', 'investment')->whereNumber('id')->name('.investment');
        Route::get('investments/{id}/statement.pdf', 'monthlyStatementPdf')->whereNumber('id')->name('.investment.statement');
        Route::get('investments/{id}/certificate.pdf', 'certificatePdf')->whereNumber('id')->name('.investment.certificate');
    });

// ── Shared statement links (public, signed -- for WhatsApp/SMS sharing) ──
Route::middleware('signed')->group(function () {
    Route::get('statements/shared/{client}', [SendStatementController::class, 'sharedView'])->name('send-statements.shared');
    Route::get('statements/shared/{client}/{account}/pdf', [SendStatementController::class, 'sharedPdf'])->name('send-statements.shared-pdf');
});

// ── All other routes require auth ─────────────────────────────────
Route::middleware('auth')->group(function () {

    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/choose-portal', fn() => view('auth.choose-portal'))->name('choose-portal');

    // Fingerprint sign-in (passkeys) — every user manages their own devices
    Route::get('security/fingerprint', [\App\Http\Controllers\WebAuthnController::class, 'index'])->name('fingerprint.index');
    Route::post('security/fingerprint/options', [\App\Http\Controllers\WebAuthnController::class, 'options'])->name('fingerprint.options');
    Route::post('security/fingerprint', [\App\Http\Controllers\WebAuthnController::class, 'store'])->name('fingerprint.store');
    Route::delete('security/fingerprint/{credential}', [\App\Http\Controllers\WebAuthnController::class, 'destroy'])->name('fingerprint.destroy');

    // ── Client portal ─────────────────────────────────────────────────
    Route::prefix('client-portal')->name('client-portal.')->middleware('role:client|group_member|group_leader')->group(function () {
        Route::get('/', [ClientPortalController::class, 'overview'])->name('dashboard');
        Route::get('/accounts', [ClientPortalController::class, 'accounts'])->name('accounts');
        Route::get('/activity', [ClientPortalController::class, 'activity'])->name('activity');
        Route::post('/switch/{client}', [ClientPortalController::class, 'switchAccount'])->name('switch');
        Route::get('/savings/{savingsAccount}', [ClientPortalController::class, 'savingsStatement'])->name('savings');
        Route::get('/savings/{savingsAccount}/pdf', [ClientPortalController::class, 'savingsStatementPdf'])->name('savings.pdf');
        Route::get('/loans/{loan}', [ClientPortalController::class, 'loanStatement'])->name('loan');
        Route::get('/loans/{loan}/pdf', [ClientPortalController::class, 'loanStatementPdf'])->name('loan.pdf');
        Route::get('/fixed-deposits/{fixedDeposit}', [ClientPortalController::class, 'fdStatement'])->name('fd');
        Route::get('/fixed-deposits/{fixedDeposit}/pdf', [ClientPortalController::class, 'fdStatementPdf'])->name('fd.pdf');
        Route::get('/fixed-deposits/{fixedDeposit}/statement', [ClientPortalController::class, 'fdMonthlyStatementPdf'])->name('fd.statement');

        Route::get('/mobile-money', [ClientPortalController::class, 'mobileMoneyIndex'])->name('mobile-money.index');
        Route::get('/mobile-money/deposit', [ClientPortalController::class, 'depositForm'])->name('mobile-money.deposit-form');
        Route::post('/mobile-money/deposit', [ClientPortalController::class, 'deposit'])->name('mobile-money.deposit');
        Route::get('/mobile-money/withdraw', [ClientPortalController::class, 'withdrawForm'])->name('mobile-money.withdraw-form');
        Route::post('/mobile-money/withdraw', [ClientPortalController::class, 'withdraw'])->name('mobile-money.withdraw');
        Route::get('/mobile-money/{mobileMoneyTransaction}/status', [ClientPortalController::class, 'mobileMoneyStatus'])->name('mobile-money.status');
        Route::post('/mobile-money/{mobileMoneyTransaction}/cancel', [ClientPortalController::class, 'mobileMoneyCancel'])->name('mobile-money.cancel');
    });

    // ── Group portal (leader / member) ────────────────────────────────
    Route::prefix('group-portal')->name('group-portal.')->group(function () {
        Route::get('/', [GroupPortalController::class, 'leaderDashboard'])
            ->middleware('role:group_leader')
            ->name('leader');
        Route::get('/members', [GroupPortalController::class, 'leaderMembers'])
            ->middleware('role:group_leader')
            ->name('leader.members');
        Route::get('/activity', [GroupPortalController::class, 'leaderActivity'])
            ->middleware('role:group_leader')
            ->name('leader.activity');
        Route::get('/members/{member}/statement', [GroupPortalController::class, 'memberStatement'])
            ->middleware('role:group_leader')
            ->name('leader.member-statement');
        Route::get('/members/{member}/statement/pdf', [GroupPortalController::class, 'memberStatementPdf'])
            ->middleware('role:group_leader')
            ->name('leader.member-statement.pdf');
        Route::get('/me', [GroupPortalController::class, 'memberOverview'])
            ->middleware('role:group_member')
            ->name('member');
        Route::get('/me/statement', [GroupPortalController::class, 'memberDashboard'])
            ->middleware('role:group_member')
            ->name('member.statement');
        Route::post('/me/transfer-to-savings', [GroupPortalController::class, 'transferToSavings'])
            ->middleware('role:group_member')
            ->name('member.transfer-to-savings');
    });

    // ── Clients ───────────────────────────────────────────────────────
    // Bulk member import (before the resource so "import" isn't read as a client id)
    Route::middleware('permission:create clients')->group(function () {
        Route::get('clients/import', [\App\Http\Controllers\ClientImportController::class, 'form'])->name('clients.import');
        Route::get('clients/import/template', [\App\Http\Controllers\ClientImportController::class, 'template'])->name('clients.import.template');
        Route::post('clients/import/preview', [\App\Http\Controllers\ClientImportController::class, 'preview'])->name('clients.import.preview');
        Route::post('clients/import/confirm', [\App\Http\Controllers\ClientImportController::class, 'confirm'])->name('clients.import.confirm');
        Route::post('clients/import/cancel', [\App\Http\Controllers\ClientImportController::class, 'cancel'])->name('clients.import.cancel');
    });
    Route::resource('clients', ClientController::class)->middleware('permission:view clients');
    Route::patch('clients/{client}/loan-recovery-minimum', [ClientController::class, 'updateLoanRecoveryMinimum'])
        ->name('clients.loan-recovery-minimum')->middleware('permission:repay loans');
    Route::patch('clients/{client}/loan-recovery-account', [ClientController::class, 'updateLoanRecoveryAccount'])
        ->name('clients.loan-recovery-account')->middleware('permission:repay loans');
    Route::patch('clients/{client}/segment', [ClientController::class, 'updateSegment'])
        ->name('clients.segment.update')->middleware('permission:edit clients');
    Route::patch('clients/{client}/relationship-manager', [ClientController::class, 'updateRelationshipManager'])
        ->name('clients.rm.update')->middleware('permission:edit clients');
    Route::post('clients/{client}/close', [\App\Http\Controllers\MemberClosureController::class, 'store'])
        ->name('clients.close')->middleware('permission:withdraw savings');
    Route::post('clients/{client}/closures/{closure}/reopen', [\App\Http\Controllers\MemberClosureController::class, 'reopen'])
        ->name('clients.reopen')->middleware('permission:withdraw savings');
    Route::post('clients/{client}/merge', [ClientController::class, 'merge'])
        ->name('clients.merge')->middleware('permission:delete clients');
    Route::post('clients/{client}/invite', [ClientController::class, 'invite'])
        ->name('clients.invite')->middleware('permission:edit clients');
    Route::post('clients/{client}/invite-members', [ClientController::class, 'inviteGroupMembers'])
        ->name('clients.invite-members')->middleware('permission:edit clients');
    Route::post('clients/{client}/membership-payment', [MemberShareController::class, 'payMembership'])
        ->name('clients.membership-payment')->middleware('permission:manage shares');
    Route::post('clients/{client}/shares', [MemberShareController::class, 'addShare'])
        ->name('clients.shares.add')->middleware('permission:manage shares');
    Route::post('clients/{client}/shares/{share}/payment', [MemberShareController::class, 'payShare'])
        ->name('clients.shares.payment')->middleware('permission:manage shares');
    Route::get('shares', [MemberShareController::class, 'index'])
        ->name('shares.index')->middleware('permission:manage shares');
    Route::get('clients/{client}/shares/statement', [MemberShareController::class, 'statement'])
        ->name('clients.shares.statement')->middleware('permission:manage shares');
    Route::get('clients/{client}/shares/statement/pdf', [MemberShareController::class, 'statementPdf'])
        ->name('clients.shares.statement-pdf')->middleware('permission:manage shares');
    Route::post('clients/{client}/shares/{share}/revalue', [MemberShareController::class, 'revalue'])
        ->name('clients.shares.revalue')->middleware('permission:manage shares');
    Route::post('shares/revalue-all', [MemberShareController::class, 'revalueAll'])
        ->name('shares.revalue-all')->middleware('permission:manage shares');
    Route::post('clients/{client}/shares/{share}/liquidate', [MemberShareController::class, 'liquidate'])
        ->name('clients.shares.liquidate')->middleware('permission:manage shares');

    // ── CRM ───────────────────────────────────────────────────────────
    Route::prefix('crm')->name('crm.')->middleware('permission:view crm')->group(function () {
        Route::get('dashboard', [CrmDashboardController::class, 'index'])->name('dashboard');
        Route::get('clients', [CrmClientController::class, 'index'])->name('clients.index');
        Route::get('clients/{client}', [CrmClientController::class, 'show'])->name('clients.show');
    });

    // ── Groups (admin) ────────────────────────────────────────────────
    Route::get('groups', [GroupController::class, 'index'])->name('groups.index')->middleware('permission:view groups');
    Route::get('groups/create', [GroupController::class, 'create'])->name('groups.create')->middleware('permission:manage groups');
    Route::post('groups', [GroupController::class, 'store'])->name('groups.store')->middleware('permission:manage groups');
    Route::get('groups/{group}', [GroupController::class, 'show'])->name('groups.show')->middleware('permission:view groups');
    Route::get('groups/{group}/statement', [GroupController::class, 'statement'])->name('groups.statement')->middleware('permission:view groups');
    Route::get('groups/{group}/edit', [GroupController::class, 'edit'])->name('groups.edit')->middleware('permission:manage groups');
    Route::put('groups/{group}', [GroupController::class, 'update'])->name('groups.update')->middleware('permission:manage groups');
    Route::post('groups/{group}/members', [GroupController::class, 'storeMember'])->name('groups.members.store')->middleware('permission:manage groups');
    Route::put('groups/{group}/members/{member}', [GroupController::class, 'updateMember'])->name('groups.members.update')->middleware('permission:manage groups');
    Route::delete('groups/{group}/members/{member}', [GroupController::class, 'destroyMember'])->name('groups.members.destroy')->middleware('permission:manage groups');
    Route::post('groups/{group}/members/{member}/send-reset', [GroupController::class, 'sendMemberReset'])->name('groups.members.send-reset')->middleware('permission:manage groups');
    Route::post('groups/{group}/members/{member}/transfer-to-savings', [GroupController::class, 'transferToSavings'])->name('groups.members.transfer-to-savings')->middleware('permission:manage groups');
    Route::get('groups/{group}/members/{member}/statement', [GroupController::class, 'memberStatement'])->name('groups.members.statement')->middleware('permission:manage groups');
    Route::post('groups/{group}/members/{member}/withdrawal-fee', [GroupController::class, 'chargeWithdrawalFee'])->name('groups.members.withdrawal-fee')->middleware('permission:manage groups');
    Route::get('groups/{group}/deposit', [GroupController::class, 'depositForm'])->name('groups.deposit')->middleware('permission:manage groups');
    Route::post('groups/{group}/deposit', [GroupController::class, 'deposit'])->name('groups.deposit.store')->middleware('permission:manage groups');
    Route::get('group-transactions/{groupTransaction}/edit', [GroupController::class, 'editTransaction'])->name('groups.transactions.edit')->middleware('permission:manage groups');
    Route::put('group-transactions/{groupTransaction}', [GroupController::class, 'updateTransaction'])->name('groups.transactions.update')->middleware('permission:manage groups');
    Route::get('groups/{group}/withdraw', [GroupController::class, 'withdrawalForm'])->name('groups.withdraw')->middleware('permission:manage groups');
    Route::post('groups/{group}/withdraw', [GroupController::class, 'withdrawal'])->name('groups.withdraw.store')->middleware('permission:manage groups');
    Route::get('groups/{group}/interest', [GroupController::class, 'interestForm'])->name('groups.interest')->middleware('permission:manage groups');
    Route::post('groups/{group}/interest', [GroupController::class, 'interest'])->name('groups.interest.store')->middleware('permission:manage groups');
    Route::get('groups/{group}/contribute', [GroupController::class, 'contributeForm'])->name('groups.contribute')->middleware('permission:manage groups');
    Route::post('groups/{group}/contribute', [GroupController::class, 'contribute'])->name('groups.contribute.store')->middleware('permission:manage groups');
    Route::get('groups/{group}/pool-withdraw', [GroupController::class, 'poolWithdrawForm'])->name('groups.pool-withdraw')->middleware('permission:manage groups');
    Route::post('groups/{group}/pool-withdraw', [GroupController::class, 'poolWithdraw'])->name('groups.pool-withdraw.store')->middleware('permission:manage groups');
    Route::delete('groups/{group}', [GroupController::class, 'destroy'])->name('groups.destroy')->middleware('permission:manage groups');

    // ── Chart of Accounts ─────────────────────────────────────────────
    Route::resource('accounts', AccountController::class)
        ->except(['destroy'])
        ->middleware('permission:view accounts');

    // ── Journal Entries ───────────────────────────────────────────────
    // NOTE: specific routes (create) must come before wildcard ({transaction})
    // Change the payment account (cash / bank / mobile money) on posted journals — account only, amounts unchanged
    Route::get('transactions/payment-account', [\App\Http\Controllers\PaymentAccountChangeController::class, 'index'])
        ->name('transactions.payment-account')->middleware('permission:create transactions');
    Route::post('transactions/payment-account', [\App\Http\Controllers\PaymentAccountChangeController::class, 'bulk'])
        ->name('transactions.payment-account.bulk')->middleware('permission:create transactions');
    Route::patch('transaction-lines/{line}/payment-account', [\App\Http\Controllers\PaymentAccountChangeController::class, 'update'])
        ->name('transactions.payment-account.line')->middleware('permission:create transactions');
    Route::get('transactions/create', [TransactionController::class, 'create'])
        ->name('transactions.create')->middleware('permission:create transactions');
    Route::post('transactions', [TransactionController::class, 'store'])
        ->name('transactions.store')->middleware('permission:create transactions');
    Route::get('transactions', [TransactionController::class, 'index'])
        ->name('transactions.index')->middleware('permission:view transactions');
    Route::get('transactions/{transaction}', [TransactionController::class, 'show'])
        ->name('transactions.show')->middleware('permission:view transactions');
    Route::get('transactions/{transaction}/edit', [TransactionController::class, 'edit'])
        ->name('transactions.edit')->middleware('permission:create transactions');
    Route::put('transactions/{transaction}', [TransactionController::class, 'update'])
        ->name('transactions.update')->middleware('permission:create transactions');
    Route::post('transactions/{transaction}/reverse', [TransactionController::class, 'reverse'])
        ->name('transactions.reverse')->middleware('permission:reverse transactions');
    Route::delete('transactions/{transaction}', [TransactionController::class, 'destroy'])
        ->name('transactions.destroy')->middleware('permission:delete transactions');

    // ── Loan Products ─────────────────────────────────────────────────
    Route::get('loan-products/schedule-preview', [LoanProductController::class, 'schedulePreview'])
        ->name('loan-products.schedule-preview')->middleware('permission:view loan-products');
    Route::resource('loan-products', LoanProductController::class)
        ->except(['destroy'])
        ->middleware('permission:view loan-products');

    // ── Loans ─────────────────────────────────────────────────────────
    // NOTE: loans/create must come before loans/{loan}
    Route::get('loans/create', [LoanController::class, 'create'])
        ->name('loans.create')->middleware('permission:create loans');
    Route::post('loans', [LoanController::class, 'store'])
        ->name('loans.store')->middleware('permission:create loans');
    Route::get('loans', [LoanController::class, 'index'])
        ->name('loans.index')->middleware('permission:view loans');
    Route::get('loans/lockups', [\App\Http\Controllers\LoanLockupController::class, 'index'])->name('loans.lockups.index')->middleware('permission:view loans');
    Route::get('loans/calculator', [\App\Http\Controllers\LoanCalculatorController::class, 'index'])
        ->name('loans.calculator')->middleware('permission:view loans');
    Route::get('loans/run', [LoanController::class, 'run'])
        ->name('loans.run')->middleware('permission:run loans');
    Route::post('loans/run', [LoanController::class, 'runProcess'])
        ->name('loans.run.process')->middleware(['permission:run loans', 'permission:repay loans']);
    Route::post('loans/run/undo', [LoanController::class, 'runUndo'])
        ->name('loans.run.undo')->middleware(['permission:run loans', 'permission:repay loans']);
    Route::middleware('permission:correct loans')->group(function () {
        Route::get('loans/import-penalties', [\App\Http\Controllers\PenaltyImportController::class, 'form'])->name('loans.import-penalties');
        Route::get('loans/import-penalties/template', [\App\Http\Controllers\PenaltyImportController::class, 'template'])->name('loans.import-penalties.template');
        Route::post('loans/import-penalties/preview', [\App\Http\Controllers\PenaltyImportController::class, 'preview'])->name('loans.import-penalties.preview');
        Route::post('loans/import-penalties/confirm', [\App\Http\Controllers\PenaltyImportController::class, 'confirm'])->name('loans.import-penalties.confirm');
        Route::post('loans/import-penalties/cancel', [\App\Http\Controllers\PenaltyImportController::class, 'cancel'])->name('loans.import-penalties.cancel');
        Route::get('loans/penalty-backfill', [\App\Http\Controllers\PenaltyBackfillController::class, 'index'])->name('loans.penalty-backfill');
        Route::post('loans/penalty-backfill', [\App\Http\Controllers\PenaltyBackfillController::class, 'apply'])->name('loans.penalty-backfill.apply');
        Route::delete('loans/penalty-backfill', [\App\Http\Controllers\PenaltyBackfillController::class, 'undo'])->name('loans.penalty-backfill.undo');
        Route::post('loans/{loan}/penalty-bf', [\App\Http\Controllers\PenaltyImportController::class, 'setForLoan'])->name('loans.penalty-bf');
        Route::post('loans/{loan}/penalty-waivers', [\App\Http\Controllers\LoanPenaltyWaiverController::class, 'store'])->name('loans.penalty-waive');
        Route::post('loans/{loan}/penalty-waivers/{waiver}/undo', [\App\Http\Controllers\LoanPenaltyWaiverController::class, 'undo'])->name('loans.penalty-waive.undo');
        Route::post('loans/{loan}/locked-up-interest', [\App\Http\Controllers\LockedUpInterestController::class, 'store'])->name('loans.locked-up-interest');
        Route::delete('loans/{loan}/locked-up-interest/{charge}', [\App\Http\Controllers\LockedUpInterestController::class, 'destroy'])->name('loans.locked-up-interest.undo');
    });
    Route::get('loans/orphan-recoveries', [\App\Http\Controllers\LoanRecoveryCleanupController::class, 'index'])
        ->name('loans.orphan-recoveries')->middleware('permission:correct loans');
    Route::delete('loans/orphan-recoveries', [\App\Http\Controllers\LoanRecoveryCleanupController::class, 'destroy'])
        ->name('loans.orphan-recoveries.destroy')->middleware('permission:correct loans');
    Route::post('loans/orphan-recoveries/overpaid', [\App\Http\Controllers\LoanRecoveryCleanupController::class, 'fixOverpaid'])
        ->name('loans.orphan-recoveries.overpaid')->middleware('permission:correct loans');
    Route::get('loans/reset', [LoanController::class, 'resetForm'])
        ->name('loans.reset')->middleware('permission:correct loans');
    Route::post('loans/reset', [LoanController::class, 'resetExecute'])
        ->name('loans.reset.execute')->middleware('permission:correct loans');
    Route::get('loans/import-locked-up', [\App\Http\Controllers\LockedUpLoanImportController::class, 'form'])->name('loans.import-locked-up')->middleware('permission:create loans');
    Route::get('loans/import-locked-up/template', [\App\Http\Controllers\LockedUpLoanImportController::class, 'template'])->name('loans.import-locked-up.template')->middleware('permission:create loans');
    Route::post('loans/import-locked-up/preview', [\App\Http\Controllers\LockedUpLoanImportController::class, 'preview'])->name('loans.import-locked-up.preview')->middleware('permission:create loans');
    Route::post('loans/import-locked-up/confirm', [\App\Http\Controllers\LockedUpLoanImportController::class, 'confirm'])->name('loans.import-locked-up.confirm')->middleware('permission:create loans');
    Route::post('loans/import-locked-up/cancel', [\App\Http\Controllers\LockedUpLoanImportController::class, 'cancel'])->name('loans.import-locked-up.cancel')->middleware('permission:create loans');
    // Loan write-offs (Locked-Up loans): DR 5121 / CR 1104 principal, DR 1106 / CR 1112 interest
    Route::get('loans/written-off', [\App\Http\Controllers\LoanWriteOffController::class, 'index'])->name('loans.write-offs')->middleware('permission:view loans');
    Route::post('loans/written-off/settings', [\App\Http\Controllers\LoanWriteOffController::class, 'saveSettings'])->name('loans.write-offs.settings')->middleware('permission:manage settings');
    Route::post('loans/{loan}/write-off', [\App\Http\Controllers\LoanWriteOffController::class, 'store'])->name('loans.write-off')->middleware('permission:write off loans');
    Route::post('loans/{loan}/write-offs/{writeOff}/undo', [\App\Http\Controllers\LoanWriteOffController::class, 'undo'])->name('loans.write-off.undo')->middleware('permission:write off loans');
    Route::post('loans/{loan}/bad-debt-recoveries', [\App\Http\Controllers\LoanWriteOffController::class, 'recover'])->name('loans.bad-debt-recover')->middleware('permission:repay loans');
    Route::delete('loans/{loan}/bad-debt-recoveries/{recovery}', [\App\Http\Controllers\LoanWriteOffController::class, 'undoRecovery'])->name('loans.bad-debt-recover.undo')->middleware('permission:correct loans');
    Route::get('loans/{loan}', [LoanController::class, 'show'])
        ->name('loans.show')->middleware('permission:view loans');
    Route::get('loans/{loan}/schedule', [LoanController::class, 'schedule'])
        ->name('loans.schedule')->middleware('permission:view loans');
    Route::post('loans/{loan}/disburse', [LoanController::class, 'disburse'])
        ->name('loans.disburse')->middleware('permission:disburse loans');
    Route::get('loans/{loan}/repay', [LoanController::class, 'repayForm'])
        ->name('loans.repay-form')->middleware('permission:repay loans');
    Route::post('loans/{loan}/repay', [LoanController::class, 'repay'])
        ->name('loans.repay')->middleware('permission:repay loans');
    Route::get('loans/{loan}/penalty-preview', [LoanController::class, 'penaltyPreview'])
        ->name('loans.penalty-preview')->middleware('permission:repay loans');
    Route::post('loans/{loan}/guarantors', [LoanController::class, 'storeGuarantor'])
        ->name('loans.guarantors.store')->middleware('permission:create loans');
    Route::delete('loans/{loan}/guarantors/{guarantor}', [LoanController::class, 'destroyGuarantor'])
        ->name('loans.guarantors.destroy')->middleware('permission:create loans');
    // Four-eyes lock-up: request (initiate loan lockup) → approvals (approver roles, checked in the service)
    Route::post('loans/{loan}/lockup', [\App\Http\Controllers\LoanLockupController::class, 'store'])->name('loans.lockups.store')->middleware('permission:initiate loan lockup');
    Route::post('loan-lockups/remind-all', [\App\Http\Controllers\LoanLockupController::class, 'remindAll'])->name('loans.lockups.remind-all')->middleware('role:super_admin');
    Route::post('loan-lockups/{lockup}/remind', [\App\Http\Controllers\LoanLockupController::class, 'remind'])->name('loans.lockups.remind')->middleware('role:super_admin');
    Route::post('loan-lockups/{lockup}/approve', [\App\Http\Controllers\LoanLockupController::class, 'approve'])->name('loans.lockups.approve')->middleware('permission:view loans');
    Route::post('loan-lockups/{lockup}/reject', [\App\Http\Controllers\LoanLockupController::class, 'reject'])->name('loans.lockups.reject')->middleware('permission:view loans');
    Route::post('loan-lockups/{lockup}/undo', [\App\Http\Controllers\LoanLockupController::class, 'undo'])->name('loans.lockups.undo')->middleware('permission:correct loans');
    Route::post('loans/{loan}/topup/preview', [\App\Http\Controllers\LoanTopUpController::class, 'preview'])
        ->name('loans.topup.preview')->middleware('permission:disburse loans');
    Route::post('loans/{loan}/topup', [\App\Http\Controllers\LoanTopUpController::class, 'store'])
        ->name('loans.topup')->middleware('permission:disburse loans');
    Route::post('loans/{loan}/topups/{topUp}/undo', [\App\Http\Controllers\LoanTopUpController::class, 'undo'])
        ->name('loans.topup.undo')->middleware('permission:correct loans');
    Route::post('loans/{loan}/activate/preview', [LoanController::class, 'activationPreview'])
        ->name('loans.activate.preview')->middleware('permission:correct loans');
    Route::post('loans/{loan}/activate', [LoanController::class, 'activate'])
        ->name('loans.activate')->middleware('permission:correct loans');
    Route::post('loans/{loan}/backdated-interest', [LoanController::class, 'backdatedInterest'])
        ->name('loans.backdated-interest')->middleware('permission:correct loans');
    Route::post('loans/{loan}/activations/{activation}/undo', [LoanController::class, 'undoActivation'])
        ->name('loans.activation.undo')->middleware('permission:correct loans');
    Route::post('loans/{loan}/correction/preview', [LoanController::class, 'correctionPreview'])
        ->name('loans.correction.preview')->middleware('permission:correct loans');
    Route::post('loans/{loan}/correction', [LoanController::class, 'correct'])
        ->name('loans.correct')->middleware('permission:correct loans');
    Route::post('loans/{loan}/corrections/{correction}/undo', [LoanController::class, 'undoCorrection'])
        ->name('loans.correction.undo')->middleware('permission:correct loans');
    Route::get('loans/{loan}/statement', [LoanController::class, 'statement'])
        ->name('loans.statement')->middleware('permission:view loans');
    Route::get('loans/{loan}/statement/pdf', [LoanController::class, 'statementPdf'])
        ->name('loans.statement-pdf')->middleware('permission:view loans');
    Route::get('loans/{loan}/schedule/pdf', [LoanController::class, 'schedulePdf'])
        ->name('loans.schedule-pdf')->middleware('permission:view loans');
    Route::delete('loans/{loan}', [LoanController::class, 'destroy'])
        ->name('loans.destroy')->middleware('permission:create loans');

    // ── Loan Provisions (General / Specific) ──────────────────────────
    Route::get('loan-provisions', [LoanProvisionController::class, 'index'])
        ->name('loan-provisions.index')->middleware('permission:view loan provisions');
    Route::post('loan-provisions', [LoanProvisionController::class, 'store'])
        ->name('loan-provisions.store')->middleware('permission:run loan provisions');
    // Old system's provision report: compare + bring its arrears ages forward
    Route::get('loan-provisions/import-arrears', [\App\Http\Controllers\ProvisionArrearsImportController::class, 'form'])->name('loan-provisions.import-arrears')->middleware('permission:run loan provisions');
    Route::get('loan-provisions/import-arrears/template', [\App\Http\Controllers\ProvisionArrearsImportController::class, 'template'])->name('loan-provisions.import-arrears.template')->middleware('permission:run loan provisions');
    Route::post('loan-provisions/import-arrears/preview', [\App\Http\Controllers\ProvisionArrearsImportController::class, 'preview'])->name('loan-provisions.import-arrears.preview')->middleware('permission:run loan provisions');
    Route::post('loan-provisions/import-arrears/confirm', [\App\Http\Controllers\ProvisionArrearsImportController::class, 'confirm'])->name('loan-provisions.import-arrears.confirm')->middleware('permission:run loan provisions');
    Route::post('loan-provisions/import-arrears/cancel', [\App\Http\Controllers\ProvisionArrearsImportController::class, 'cancel'])->name('loan-provisions.import-arrears.cancel')->middleware('permission:run loan provisions');
    Route::post('loan-provisions/import-arrears/clear', [\App\Http\Controllers\ProvisionArrearsImportController::class, 'clear'])->name('loan-provisions.import-arrears.clear')->middleware('permission:run loan provisions');
    Route::post('loan-provisions/{loanProvision}/remove-baseline', [\App\Http\Controllers\ProvisionArrearsImportController::class, 'removeBaseline'])->name('loan-provisions.remove-baseline')->middleware('permission:run loan provisions');
    Route::get('loan-provisions/{loanProvision}', [LoanProvisionController::class, 'show'])
        ->name('loan-provisions.show')->middleware('permission:view loan provisions');

    // ── Savings Products ──────────────────────────────────────────────
    Route::resource('savings-products', SavingsProductController::class)
        ->except(['destroy'])
        ->middleware('permission:view savings-products');

    // ── Savings Accounts ──────────────────────────────────────────────
    // NOTE: savings/create must come before savings/{saving}
    Route::middleware('role:super_admin')->group(function () {
        Route::get('savings/opening-check', [\App\Http\Controllers\OpeningBalanceCheckController::class, 'index'])->name('savings.opening-check');
        Route::post('savings/opening-check/link', [\App\Http\Controllers\OpeningBalanceCheckController::class, 'link'])->name('savings.opening-check.link');
        Route::delete('savings/opening-check/{row}', [\App\Http\Controllers\OpeningBalanceCheckController::class, 'remove'])->name('savings.opening-check.remove');
    });
    Route::get('savings/import-opening', [\App\Http\Controllers\SavingsOpeningImportController::class, 'form'])->name('savings.import-opening')->middleware('permission:create savings');
    Route::get('savings/import-opening/template', [\App\Http\Controllers\SavingsOpeningImportController::class, 'template'])->name('savings.import-opening.template')->middleware('permission:create savings');
    Route::post('savings/import-opening/preview', [\App\Http\Controllers\SavingsOpeningImportController::class, 'preview'])->name('savings.import-opening.preview')->middleware('permission:create savings');
    Route::post('savings/import-opening/confirm', [\App\Http\Controllers\SavingsOpeningImportController::class, 'confirm'])->name('savings.import-opening.confirm')->middleware('permission:create savings');
    Route::post('savings/import-opening/cancel', [\App\Http\Controllers\SavingsOpeningImportController::class, 'cancel'])->name('savings.import-opening.cancel')->middleware('permission:create savings');
    Route::get('savings/create', [SavingsAccountController::class, 'create'])
        ->name('savings.create')->middleware('permission:create savings');
    Route::post('savings', [SavingsAccountController::class, 'store'])
        ->name('savings.store')->middleware('permission:create savings');
    Route::get('savings', [SavingsAccountController::class, 'index'])
        ->name('savings.index')->middleware('permission:view savings');
    Route::get('savings/{saving}', [SavingsAccountController::class, 'show'])
        ->name('savings.show')->middleware('permission:view savings');
    Route::get('savings/{saving}/deposit', [SavingsAccountController::class, 'depositForm'])
        ->name('savings.deposit-form')->middleware('permission:deposit savings');
    Route::post('savings/{saving}/deposit', [SavingsAccountController::class, 'deposit'])
        ->name('savings.deposit')->middleware('permission:deposit savings');
    Route::get('savings/{saving}/withdraw', [SavingsAccountController::class, 'withdrawForm'])
        ->name('savings.withdraw-form')->middleware('permission:withdraw savings');
    Route::post('savings/{saving}/withdraw', [SavingsAccountController::class, 'withdraw'])
        ->name('savings.withdraw')->middleware('permission:withdraw savings');
    Route::get('savings/{saving}/transfer', [SavingsAccountController::class, 'transferForm'])
        ->name('savings.transfer-form')->middleware('permission:transfer savings');
    Route::post('savings/{saving}/transfer', [SavingsAccountController::class, 'transfer'])
        ->name('savings.transfer')->middleware('permission:transfer savings');
    Route::get('savings/{saving}/statement', [SavingsAccountController::class, 'statement'])
        ->name('savings.statement')->middleware('permission:view savings');
    Route::get('savings/{saving}/statement/pdf', [SavingsAccountController::class, 'statementPdf'])
        ->name('savings.statement-pdf')->middleware('permission:view savings');
    Route::post('savings/{saving}/post-interest', [SavingsAccountController::class, 'postInterest'])
        ->name('savings.post-interest')->middleware('permission:deposit savings');
    Route::post('savings/post-interest-bulk', [SavingsAccountController::class, 'postInterestBulk'])
        ->name('savings.post-interest-bulk')->middleware('permission:deposit savings');
    Route::post('savings/reverse-interest-bulk', [SavingsAccountController::class, 'reverseInterestBulk'])
        ->name('savings.reverse-interest-bulk')->middleware('permission:deposit savings');
    Route::post('savings/{saving}/dormant', [SavingsAccountController::class, 'markDormant'])
        ->name('savings.dormant')->middleware('permission:deposit savings');
    Route::post('savings/{saving}/close', [SavingsAccountController::class, 'close'])
        ->name('savings.close')->middleware('permission:deposit savings');
    Route::post('savings/{saving}/reactivate', [SavingsAccountController::class, 'reactivate'])
        ->name('savings.reactivate')->middleware('permission:deposit savings');
    Route::delete('savings/{saving}', [SavingsAccountController::class, 'destroy'])
        ->name('savings.destroy')->middleware('permission:deposit savings');

    // ── Fixed Deposit Products ────────────────────────────────────────
    Route::resource('fd-products', FixedDepositProductController::class)
        ->except(['destroy'])
        ->middleware('permission:view fd-products');

    // ── Fixed Deposits ────────────────────────────────────────────────
    // NOTE: fixed-deposits/create must come before fixed-deposits/{fixedDeposit}
    Route::get('fixed-deposits/create', [FixedDepositController::class, 'create'])
        ->name('fixed-deposits.create')->middleware('permission:create fixed-deposits');
    Route::post('fixed-deposits', [FixedDepositController::class, 'store'])
        ->name('fixed-deposits.store')->middleware('permission:create fixed-deposits');
    Route::get('fixed-deposits', [FixedDepositController::class, 'index'])
        ->name('fixed-deposits.index')->middleware('permission:view fixed-deposits');
    Route::post('fixed-deposits/accrue-interest-bulk', [FixedDepositController::class, 'accrueInterestBulk'])
        ->name('fixed-deposits.accrue-interest-bulk')->middleware('permission:mature fixed-deposits');
    Route::get('fixed-deposits/{fixedDeposit}', [FixedDepositController::class, 'show'])
        ->name('fixed-deposits.show')->middleware('permission:view fixed-deposits');
    Route::post('fixed-deposits/{fixedDeposit}/correct-rate', [FixedDepositController::class, 'correctRate'])
        ->name('fixed-deposits.correct-rate')->middleware('permission:mature fixed-deposits');
    Route::get('fixed-deposits/{fixedDeposit}/mature', [FixedDepositController::class, 'matureForm'])
        ->name('fixed-deposits.mature-form')->middleware('permission:mature fixed-deposits');
    Route::post('fixed-deposits/{fixedDeposit}/mature', [FixedDepositController::class, 'mature'])
        ->name('fixed-deposits.mature')->middleware('permission:mature fixed-deposits');
    Route::get('fixed-deposits/{fixedDeposit}/break', [FixedDepositController::class, 'breakForm'])
        ->name('fixed-deposits.break-form')->middleware('permission:mature fixed-deposits');
    Route::post('fixed-deposits/{fixedDeposit}/break', [FixedDepositController::class, 'breakDeposit'])
        ->name('fixed-deposits.break')->middleware('permission:mature fixed-deposits');
    Route::post('fixed-deposits/{fixedDeposit}/accrue', [FixedDepositController::class, 'accrueOne'])
        ->name('fixed-deposits.accrue-one')->middleware('permission:mature fixed-deposits');
    Route::get('fixed-deposits/{fixedDeposit}/statement', [FixedDepositController::class, 'statement'])
        ->name('fixed-deposits.statement')->middleware('permission:view fixed-deposits');
    Route::get('fixed-deposits/{fixedDeposit}/certificate', [FixedDepositController::class, 'certificate'])
        ->name('fixed-deposits.certificate')->middleware('permission:view fixed-deposits');

    // ── Reports (Financial Reports section) ────────────────────────────
    Route::prefix('reports')->name('reports.')->middleware('permission:view reports')->group(function () {
        Route::get('/', [ReportController::class, 'index'])->name('index');
        Route::get('trial-balance', [ReportController::class, 'trialBalance'])->name('trial-balance');
        Route::get('income-statement', [ReportController::class, 'incomeStatement'])->name('income-statement');
        Route::get('balance-sheet', [ReportController::class, 'balanceSheet'])->name('balance-sheet');
        Route::get('general-ledger', [ReportController::class, 'generalLedger'])->name('general-ledger');
        Route::get('repayment-schedule', [ReportController::class, 'repaymentSchedule'])->name('repayment-schedule');
        Route::get('interest-income', [ReportController::class, 'interestIncome'])->name('interest-income');
        Route::get('member-summary', [ReportController::class, 'memberSummary'])->name('member-summary');
    });

    // ── Reports (Loan Reports section) ──────────────────────────────────
    Route::prefix('reports')->name('reports.')->middleware('permission:view loan reports')->group(function () {
        Route::get('loan-portfolio', [ReportController::class, 'loanPortfolio'])->name('loan-portfolio');
        Route::get('loan-aging', [ReportController::class, 'loanAging'])->name('loan-aging');
    });
    Route::prefix('loan-reports')->name('loan-reports.')->middleware('permission:view loan reports')->group(function () {
        Route::get('disbursements', [LoanReportController::class, 'disbursements'])->name('disbursements');
        Route::get('recoveries', [LoanReportController::class, 'recoveries'])->name('recoveries');
        Route::get('penalties', [LoanReportController::class, 'penalties'])->name('penalties');
        Route::post('recoveries/{loan}/comment', [LoanReportController::class, 'addComment'])->name('add-comment');
    });

    // ── Reports (Savings Reports section) ───────────────────────────────
    Route::prefix('reports')->name('reports.')->middleware('permission:view savings reports')->group(function () {
        Route::get('savings-balances', [ReportController::class, 'savingsBalances'])->name('savings-balances');
        Route::get('fd-maturity', [ReportController::class, 'fixedDepositMaturity'])->name('fd-maturity');
    });

    // ── Send Statements ───────────────────────────────────────────────
    Route::middleware('permission:send statements')->group(function () {
        Route::get('send-statements', [SendStatementController::class, 'index'])->name('send-statements.index');
        Route::post('send-statements', [SendStatementController::class, 'send'])->name('send-statements.send');
    });

    // ── Send SMS ────────────────────────────────────────────────────────
    Route::middleware('permission:send sms')->group(function () {
        Route::get('send-sms', [SendSmsController::class, 'index'])->name('send-sms.index');
        Route::post('send-sms', [SendSmsController::class, 'send'])->name('send-sms.send');
        Route::get('send-sms/reports', [SendSmsController::class, 'reports'])->name('send-sms.reports');
        Route::get('send-sms/subscription', [SmsSubscriptionController::class, 'index'])->name('send-sms.subscription');
        Route::post('send-sms/subscribe', [SmsSubscriptionController::class, 'store'])->name('send-sms.subscribe');
    });

    // ── Send Email (CRM) ───────────────────────────────────────────────
    Route::middleware('permission:send emails')->group(function () {
        Route::get('send-email', [\App\Http\Controllers\SendEmailController::class, 'index'])->name('send-email.index');
        Route::post('send-email', [\App\Http\Controllers\SendEmailController::class, 'send'])->name('send-email.send');
        Route::get('send-email/reports', [\App\Http\Controllers\SendEmailController::class, 'reports'])->name('send-email.reports');
    });

    // ── Mobile Money (admin approval of client-initiated withdrawals) ──
    Route::prefix('mobile-money')->name('mobile-money.')->middleware('permission:approve mobile money')->group(function () {
        Route::get('/', [MobileMoneyController::class, 'index'])->name('index');
        Route::post('/{mobileMoneyTransaction}/approve', [MobileMoneyController::class, 'approve'])->name('approve');
        Route::post('/{mobileMoneyTransaction}/reject', [MobileMoneyController::class, 'reject'])->name('reject');
        Route::post('/{mobileMoneyTransaction}/refresh', [MobileMoneyController::class, 'refresh'])->name('refresh');
    });

    // ── Quick Teller ──────────────────────────────────────────────────
    Route::middleware('permission:use teller')->group(function () {
        Route::get('teller', [TellerController::class, 'index'])->name('teller.index');
        Route::get('teller/search-client', [TellerController::class, 'searchClient'])->name('teller.search-client');
        Route::post('teller/deposit', [TellerController::class, 'deposit'])->name('teller.deposit');
        Route::post('teller/withdraw', [TellerController::class, 'withdraw'])->name('teller.withdraw');
    });

    // ── Branches ──────────────────────────────────────────────────────
    Route::resource('branches', BranchController::class)
        ->except(['destroy'])
        ->middleware('permission:manage branches');

    // ── Client Segments ──────────────────────────────────────────────
    Route::resource('client-segments', ClientSegmentController::class)
        ->only(['index', 'create', 'store', 'edit', 'update', 'destroy'])
        ->middleware('permission:manage client segments');

    // ── Close Accounts (admin bulk closure of savings accounts) ───────
    Route::middleware('permission:close accounts')->group(function () {
        Route::get('close-accounts', [CloseAccountsController::class, 'index'])->name('close-accounts.index');
        Route::post('close-accounts', [CloseAccountsController::class, 'close'])->name('close-accounts.close');
    });

    // ── Clients Eligible for Closing (zero product/transaction footprint) ──
    Route::middleware('permission:manage client closure')->group(function () {
        Route::get('clients-eligible-for-closing', [ClientClosureController::class, 'index'])->name('client-closure.index');
        Route::post('clients-eligible-for-closing/mark-inactive', [ClientClosureController::class, 'markInactive'])->name('client-closure.mark-inactive');
    });

    // ── User Management ───────────────────────────────────────────────
    Route::middleware('permission:manage users')->group(function () {
        Route::resource('users', UserController::class)->except(['destroy']);
        Route::post('users/{user}/toggle-status', [UserController::class, 'toggleStatus'])->name('users.toggle-status');
        Route::delete('users/{user}/portal-clients/{client}', [UserController::class, 'detachPortalClient'])->name('users.portal-clients.detach');
        Route::post('users/{user}/toggle-rm', [UserController::class, 'toggleRelationshipManager'])->name('users.toggle-rm');
        Route::post('users/{user}/send-invite', [UserController::class, 'sendInvite'])->name('users.send-invite');
        Route::post('users/{user}/assign-role', [UserController::class, 'assignRole'])->name('users.assign-role');
        Route::post('users/{user}/permissions', [App\Http\Controllers\RoleController::class, 'updateUserPermissions'])->name('users.permissions');
    });

    // ── Roles & Permissions ────────────────────────────────────────────
    Route::middleware('role:super_admin')->group(function () {
        Route::get('roles', [App\Http\Controllers\RoleController::class, 'index'])->name('roles.index');
        Route::post('roles', [App\Http\Controllers\RoleController::class, 'store'])->name('roles.store');
        Route::get('roles/{role}/edit', [App\Http\Controllers\RoleController::class, 'edit'])->name('roles.edit');
        Route::put('roles/{role}', [App\Http\Controllers\RoleController::class, 'update'])->name('roles.update');
        Route::delete('roles/{role}', [App\Http\Controllers\RoleController::class, 'destroy'])->name('roles.destroy');
    });

    // ── System Settings ───────────────────────────────────────────────
    Route::middleware('permission:manage settings')->group(function () {
        Route::get('settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::post('settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::post('settings/logo', [SettingsController::class, 'uploadLogo'])->name('settings.logo');
        Route::delete('settings/logo', [SettingsController::class, 'removeLogo'])->name('settings.logo.remove');
        Route::post('settings/stamp', [SettingsController::class, 'uploadStamp'])->name('settings.stamp');
        Route::delete('settings/stamp', [SettingsController::class, 'removeStamp'])->name('settings.stamp.remove');
        Route::post('settings/stamp/design', [SettingsController::class, 'stampDesign'])->name('settings.stamp.design');
        Route::get('settings/stamp/preview', [SettingsController::class, 'stampPreview'])->name('settings.stamp.preview');
        Route::post('settings/reconcile', [SettingsController::class, 'reconcile'])->name('settings.reconcile');
        Route::get('settings/ai', [\App\Http\Controllers\AiAssistantController::class, 'settings'])->name('settings.ai');
        Route::post('settings/ai', [\App\Http\Controllers\AiAssistantController::class, 'saveSettings'])->name('settings.ai.save');
        Route::post('settings/ai/test', [\App\Http\Controllers\AiAssistantController::class, 'test'])->name('settings.ai.test');
        Route::get('settings/account-closure', [\App\Http\Controllers\MemberClosureController::class, 'settings'])->name('settings.account-closure');
        Route::post('settings/account-closure', [\App\Http\Controllers\MemberClosureController::class, 'saveSettings'])->name('settings.account-closure.save');
        Route::get('settings/overdraft', [\App\Http\Controllers\OverdraftController::class, 'index'])->name('settings.overdraft');
        Route::post('settings/overdraft', [\App\Http\Controllers\OverdraftController::class, 'update'])->name('settings.overdraft.update');
        Route::get('settings/loan-interest-methods', [SettingsController::class, 'loanInterestMethods'])->name('settings.loan-interest-methods');
        Route::post('settings/loan-interest-methods', [SettingsController::class, 'applyLoanInterestMethods'])->name('settings.loan-interest-methods.apply');
        Route::post('settings/loan-interest-methods/move', [SettingsController::class, 'moveLoansToMatchingProduct'])->name('settings.loan-interest-methods.move');
        Route::post('settings/fd-maturity-to-savings', [SettingsController::class, 'fdMaturityToSavings'])->name('settings.fd-maturity-to-savings');
        Route::post('settings/locked-up-loans/verify', [SettingsController::class, 'verifyLockedUpLoans'])->name('settings.locked-up-loans.verify');
        Route::post('settings/locked-up-loans/fix', [SettingsController::class, 'fixLockedUpLoans'])->name('settings.locked-up-loans.fix');
        Route::post('settings/locked-up-loans/import', [SettingsController::class, 'importLockedUpLoans'])->name('settings.locked-up-loans.import');
        Route::post('settings/add-delete-transactions-permission', [SettingsController::class, 'addDeleteTransactionsPermission'])->name('settings.add-delete-transactions-permission');
        Route::post('settings/sync-super-admin-permissions', [SettingsController::class, 'syncSuperAdminPermissions'])->name('settings.sync-super-admin-permissions');
        Route::post('settings/migrate/preview', [SettingsController::class, 'previewMigrations'])->name('settings.migrate.preview');
        Route::post('settings/migrate', [SettingsController::class, 'migrate'])->name('settings.migrate');
        Route::post('settings/seed', [SettingsController::class, 'seed'])->name('settings.seed');
        Route::post('settings/clear-cache', [SettingsController::class, 'clearCache'])->name('settings.clear-cache');
        Route::post('settings/check-server-ip', [SettingsController::class, 'checkServerIp'])->name('settings.check-server-ip');
    });

    // ── Loan Penalty Tiers ──────────────────────────────────────────────
    Route::middleware('permission:manage loan penalty tiers')->group(function () {
        Route::get('loan-penalty-tiers', [LoanPenaltyTierController::class, 'edit'])->name('loan-penalty-tiers.edit');
        Route::put('loan-penalty-tiers', [LoanPenaltyTierController::class, 'update'])->name('loan-penalty-tiers.update');
    });

    // ── Savings Interest Tiers ──────────────────────────────────────────
    // Floating AI assistant (read-only questions about the data)
    Route::post('ai/chat', [\App\Http\Controllers\AiAssistantController::class, 'chat'])->name('ai.chat')->middleware(['permission:use ai assistant', 'throttle:20,1']);
    Route::post('ai/reset', [\App\Http\Controllers\AiAssistantController::class, 'reset'])->name('ai.reset')->middleware('permission:use ai assistant');

    // Accounting → Segment Check (journal lines that count under no segment) + tagging lines to a segment
    Route::get('segment-check', [\App\Http\Controllers\SegmentCheckController::class, 'index'])->name('segments.check')->middleware('permission:view transactions');
    Route::post('segment-check/assign', [\App\Http\Controllers\SegmentCheckController::class, 'assign'])->name('segments.assign')->middleware('permission:create transactions');

    // Accounting → Running Interest (savings interest runs per product)
    Route::middleware('permission:run savings interest')->group(function () {
        Route::get('savings-interest', [\App\Http\Controllers\SavingsInterestController::class, 'index'])->name('savings-interest.index');
        Route::get('overdraft-charges', [\App\Http\Controllers\OverdraftRunController::class, 'index'])->name('overdraft.run');
        Route::post('overdraft-charges', [\App\Http\Controllers\OverdraftRunController::class, 'run'])->name('overdraft.run.process');
        Route::post('overdraft-charges/{run}/undo', [\App\Http\Controllers\OverdraftRunController::class, 'undo'])->name('overdraft.run.undo');
        Route::post('savings-interest/groups/run', [\App\Http\Controllers\SavingsInterestController::class, 'runGroups'])->name('savings-interest.groups.run');
        Route::post('savings-interest/groups/undo', [\App\Http\Controllers\SavingsInterestController::class, 'undoGroups'])->name('savings-interest.groups.undo');
        Route::post('savings-interest/groups/rate', [\App\Http\Controllers\SavingsInterestController::class, 'saveGroupRate'])->name('savings-interest.groups.rate');
        // Old-system group interest (1 Jan – 31 Jul 2026) brought forward onto members' group statements
        Route::get('savings-interest/groups/brought-forward', [\App\Http\Controllers\GroupInterestBroughtForwardController::class, 'form'])->name('group-interest-bf.form');
        Route::post('savings-interest/groups/brought-forward/preview', [\App\Http\Controllers\GroupInterestBroughtForwardController::class, 'preview'])->name('group-interest-bf.preview');
        Route::post('savings-interest/groups/brought-forward/options', [\App\Http\Controllers\GroupInterestBroughtForwardController::class, 'options'])->name('group-interest-bf.options');
        Route::post('savings-interest/groups/brought-forward/confirm', [\App\Http\Controllers\GroupInterestBroughtForwardController::class, 'confirm'])->name('group-interest-bf.confirm');
        Route::post('savings-interest/groups/brought-forward/cancel', [\App\Http\Controllers\GroupInterestBroughtForwardController::class, 'cancel'])->name('group-interest-bf.cancel');
        Route::post('savings-interest/groups/brought-forward/{group}/undo', [\App\Http\Controllers\GroupInterestBroughtForwardController::class, 'undo'])->name('group-interest-bf.undo');
        Route::post('savings-interest/{product}/to-statements', [\App\Http\Controllers\SavingsInterestController::class, 'toStatements'])->name('savings-interest.to-statements');
        Route::post('savings-interest/{product}/run', [\App\Http\Controllers\SavingsInterestController::class, 'run'])->name('savings-interest.run');
        Route::post('savings-interest/{product}/bands', [\App\Http\Controllers\SavingsInterestController::class, 'saveBands'])->name('savings-interest.bands');
        Route::post('savings-interest/{product}/special', [\App\Http\Controllers\SavingsInterestController::class, 'saveSpecial'])->name('savings-interest.special');
        Route::get('savings-interest/runs/{run}', [\App\Http\Controllers\SavingsInterestController::class, 'show'])->name('savings-interest.show');
        Route::delete('savings-interest/runs/{run}', [\App\Http\Controllers\SavingsInterestController::class, 'undo'])->name('savings-interest.undo');
    });

    Route::middleware('permission:manage savings interest tiers')->group(function () {
        Route::get('savings-interest-tiers', [SavingsInterestTierController::class, 'edit'])->name('savings-interest-tiers.edit');
        Route::put('savings-interest-tiers', [SavingsInterestTierController::class, 'update'])->name('savings-interest-tiers.update');
    });

    // ── Audit Log ─────────────────────────────────────────────────────
    Route::middleware('permission:view audit log')->group(function () {
        Route::get('audit', [AuditLogController::class, 'index'])->name('audit.index');
    });

    // ── Financial Periods ─────────────────────────────────────────────
    Route::middleware('permission:manage financial periods')->group(function () {
        Route::get('periods', [FinancialPeriodController::class, 'index'])->name('periods.index');
        Route::post('periods/{period}/close', [FinancialPeriodController::class, 'closeMonth'])->name('periods.close');
        Route::post('periods/{period}/reopen', [FinancialPeriodController::class, 'reopenMonth'])->name('periods.reopen');
        Route::post('periods/year/{year}/close', [FinancialPeriodController::class, 'closeYear'])->name('periods.year.close');
        Route::post('periods/year/{year}/reopen', [FinancialPeriodController::class, 'reopenYear'])->name('periods.year.reopen');
    });

    // ── User Manual PDF ──────────────────────────────────────────────
    Route::get('manual/pdf', function () {
        $orgName = \App\Models\SystemSetting::get('org_name', 'ElTech Finance');
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.user-manual', compact('orgName'))
            ->setPaper('a4', 'portrait');
        return $pdf->download('ElTech-Finance-User-Manual.pdf');
    })->name('manual.pdf')->middleware('role:super_admin|admin');

    // ── Database Backup ───────────────────────────────────────────────
    Route::middleware('permission:manage backup')->group(function () {
        Route::get('backup', [BackupController::class, 'index'])->name('backup.index');
        Route::post('backup/create', [BackupController::class, 'create'])->name('backup.create');
        Route::get('backup/download/{filename}', [BackupController::class, 'download'])->name('backup.download');
        Route::delete('backup/{filename}', [BackupController::class, 'destroy'])->name('backup.destroy');
    });

    // ── Employees (static paths before {employee}) ────────────────────
    Route::middleware('permission:view employees')->group(function () {
        Route::get('employees', [EmployeeController::class, 'index'])->name('employees.index');
    });
    Route::middleware('permission:create employees')->group(function () {
        Route::get('employees/create', [EmployeeController::class, 'create'])->name('employees.create');
        Route::post('employees', [EmployeeController::class, 'store'])->name('employees.store');
    });
    Route::middleware('permission:view employees')->group(function () {
        Route::get('employees/{employee}', [EmployeeController::class, 'show'])->name('employees.show');
    });
    Route::middleware('permission:edit employees')->group(function () {
        Route::get('employees/{employee}/edit', [EmployeeController::class, 'edit'])->name('employees.edit');
        Route::put('employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');
    });

    // ── Payroll (payroll/create before payroll/{payroll}) ─────────────
    Route::middleware('permission:view payroll')->group(function () {
        Route::get('payroll', [PayrollController::class, 'index'])->name('payroll.index');
    });
    Route::middleware('permission:create payroll')->group(function () {
        Route::get('payroll/create', [PayrollController::class, 'create'])->name('payroll.create');
        Route::post('payroll', [PayrollController::class, 'store'])->name('payroll.store');
        Route::get('payroll/{payroll}/edit', [PayrollController::class, 'edit'])->name('payroll.edit');
        Route::put('payroll/{payroll}', [PayrollController::class, 'update'])->name('payroll.update');
    });
    Route::middleware('permission:view payroll')->group(function () {
        Route::get('payroll/{payroll}', [PayrollController::class, 'show'])->name('payroll.show');
    });
    Route::post('payroll/{payroll}/process', [PayrollController::class, 'process'])
        ->name('payroll.process')->middleware('permission:process payroll');
    Route::delete('payroll/{payroll}', [PayrollController::class, 'destroy'])
        ->name('payroll.destroy')->middleware('permission:delete payroll');

}); // end auth
