<?php

use App\Http\Controllers\AuditTrailController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BankMutationController;
use App\Http\Controllers\ConsolidatedReportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\JournalEntryController;
use App\Http\Controllers\MasterController;
use App\Http\Controllers\OpeningBalanceController;
use App\Http\Controllers\PeriodClosingController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PostedJournalCorrectionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\UnitSelectionController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Redirect Root to Application Dashboard or Login
Route::get('/', function () {
    return auth()->check() ? redirect('/app/units') : redirect('/login');
});

// Guest Routes
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// Pemilihan unit, sebelum ada unit aktif
Route::middleware(['auth', 'active-user'])->prefix('app')->group(function () {
    Route::get('/units', [UnitSelectionController::class, 'index'])->name('units.index');
    Route::post('/units/select', [UnitSelectionController::class, 'select'])->name('units.select');
});

// Laporan Gabungan membaca semua unit, jadi tidak memakai unit aktif
Route::middleware(['auth', 'active-user', 'consolidated'])->prefix('app/consolidated')->group(function () {
    Route::get('/reconciliation', [ConsolidatedReportController::class, 'reconciliation'])->name('consolidated.reconciliation');
    Route::get('/{report}', [ConsolidatedReportController::class, 'show'])->whereIn('report', ['income-statement', 'balance-sheet', 'equity-statement', 'cash-flow'])->name('consolidated.show');
    Route::get('/{report}/export', [ConsolidatedReportController::class, 'export'])->whereIn('report', ['income-statement', 'balance-sheet', 'equity-statement', 'cash-flow'])->name('consolidated.export');
});

// Authenticated Application Routes
Route::middleware(['auth', 'active-user', 'unit'])->prefix('app')->group(function () {

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // AI Assistant
    Route::post('/ai-chat', [\App\Http\Controllers\AiAssistantController::class, 'chat'])->name('ai-chat');
    Route::get('/ai-chat/sessions', [\App\Http\Controllers\AiAssistantController::class, 'sessions'])->name('ai-chat.sessions');
    Route::post('/ai-chat/sessions', [\App\Http\Controllers\AiAssistantController::class, 'createSession'])->name('ai-chat.create-session');
    Route::put('/ai-chat/sessions/{id}', [\App\Http\Controllers\AiAssistantController::class, 'renameSession'])->name('ai-chat.rename-session');
    Route::delete('/ai-chat/sessions/{id}', [\App\Http\Controllers\AiAssistantController::class, 'deleteSession'])->name('ai-chat.delete-session');
    Route::get('/ai-chat/history/{sessionId?}', [\App\Http\Controllers\AiAssistantController::class, 'history'])->name('ai-chat.history');
    // Profil (All Auth Users)
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::post('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');

    // Transaksi
    Route::get('/journal-entries', [JournalEntryController::class, 'index'])->name('journal-entries.index');
    Route::get('/journal-entries/create', [JournalEntryController::class, 'create'])->name('journal-entries.create');
    Route::get('/journal-entries/{journalEntry}', [JournalEntryController::class, 'show'])->name('journal-entries.show');
    Route::post('/journal-entries', [JournalEntryController::class, 'store'])->name('journal-entries.store');
    Route::get('/journal-entries/{journalEntry}/edit', [JournalEntryController::class, 'edit'])->name('journal-entries.edit');
    Route::put('/journal-entries/{journalEntry}', [JournalEntryController::class, 'update'])->name('journal-entries.update');
    Route::post('/journal-entries/{journalEntry}/submit', [JournalEntryController::class, 'submit'])->name('journal-entries.submit');
    Route::post('/journal-entries/{journalEntry}/approve', [JournalEntryController::class, 'approve'])->name('journal-entries.approve');
    Route::post('/journal-entries/{journalEntry}/reject', [JournalEntryController::class, 'reject'])->name('journal-entries.reject');
    Route::post('/journal-entries/{journalEntry}/update-lines', [JournalEntryController::class, 'updateLines'])->name('journal-entries.update-lines');

    Route::post('/journal-entries/bulk-submit', [JournalEntryController::class, 'bulkSubmit'])->name('journal-entries.bulk-submit');
    Route::middleware(['role:owner|finance'])->group(function () {
        Route::post('/journal-entries/bulk-approve', [JournalEntryController::class, 'bulkApprove'])->name('journal-entries.bulk-approve');
        Route::post('/journal-entries/bulk-reject', [JournalEntryController::class, 'bulkReject'])->name('journal-entries.bulk-reject');
        Route::get('/journal-entries/{journalEntry}/correction', [PostedJournalCorrectionController::class, 'edit'])->name('journal-entries.correction.edit');
        Route::put('/journal-entries/{journalEntry}/correction', [PostedJournalCorrectionController::class, 'update'])->name('journal-entries.correction.update');
    });
    Route::post('/journal-entries/bulk-delete', [JournalEntryController::class, 'bulkDelete'])->name('journal-entries.bulk-delete');

    Route::get('/bank-mutations', [BankMutationController::class, 'index'])->name('bank-mutations.index');
    Route::post('/bank-mutations', [BankMutationController::class, 'store'])->name('bank-mutations.store');
    Route::put('/bank-mutations/{bankMutation}', [BankMutationController::class, 'update'])->name('bank-mutations.update');
    Route::post('/bank-mutations/import', [BankMutationController::class, 'import'])->name('bank-mutations.import');
    Route::get('/bank-mutations/template/jenius', [BankMutationController::class, 'jeniusTemplate'])->name('bank-mutations.template.jenius');
    Route::post('/bank-mutations/{bankMutation}/generate-draft', [BankMutationController::class, 'generateDraft'])->name('bank-mutations.generate-draft');
    Route::post('/bank-mutations/{bankMutation}/match-api', [BankMutationController::class, 'matchApi'])->name('bank-mutations.match-api');
    Route::post('/bank-mutations/bulk-generate-draft', [BankMutationController::class, 'bulkGenerateDraft'])->name('bank-mutations.bulk-generate-draft');
    Route::post('/bank-mutations/bulk-match-api', [BankMutationController::class, 'bulkMatchApi'])->name('bank-mutations.bulk-match-api');
    Route::post('/bank-mutations/bulk-delete', [BankMutationController::class, 'bulkDelete'])->name('bank-mutations.bulk-delete');

    Route::get('/transaction-archive', [BankMutationController::class, 'archive'])->name('transaction-archive.index');
    
    // Integrasi Belanja Workshop
    Route::middleware(['purchase-request-unit'])->group(function () {
        Route::get('/purchase-requests', [\App\Http\Controllers\PurchaseRequestWebController::class, 'index'])->name('purchase-requests.index');
        Route::post('/purchase-requests/{purchaseRequest}/status', [\App\Http\Controllers\PurchaseRequestStatusController::class, 'updateStatus'])->name('purchase-requests.update-status');
    });


    Route::get('/draft-journals', [JournalEntryController::class, 'draftJournals'])->name('draft-journals.index');

    // Laporan Keuangan (Owner & Finance)
    Route::middleware(['role:owner|finance'])->group(function () {
        Route::get('/general-ledger', [ReportController::class, 'generalLedger'])->name('reports.general-ledger');
        Route::get('/general-ledger/export', [ReportController::class, 'exportGeneralLedger'])->name('reports.general-ledger.export');

        Route::get('/trial-balance', [ReportController::class, 'trialBalance'])->name('reports.trial-balance');
        Route::get('/trial-balance/export', [ReportController::class, 'exportTrialBalance'])->name('reports.trial-balance.export');

        Route::get('/income-statement', [ReportController::class, 'incomeStatement'])->name('reports.income-statement');
        Route::get('/income-statement/export', [ReportController::class, 'exportIncomeStatement'])->name('reports.income-statement.export');

        Route::get('/balance-sheet', [ReportController::class, 'balanceSheet'])->name('reports.balance-sheet');
        Route::get('/balance-sheet/export', [ReportController::class, 'exportBalanceSheet'])->name('reports.balance-sheet.export');

        Route::get('/equity-statement', [ReportController::class, 'equityStatement'])->name('reports.equity-statement');
        Route::get('/equity-statement/export', [ReportController::class, 'exportEquityStatement'])->name('reports.equity-statement.export');

        Route::get('/cash-flow-statement', [ReportController::class, 'cashFlow'])->name('reports.cash-flow');
        Route::get('/cash-flow-statement/export', [ReportController::class, 'exportCashFlow'])->name('reports.cash-flow.export');
    });

    // Master Data & Pengaturan
    Route::get('/accounts', [MasterController::class, 'accounts'])->name('master.accounts');

    // Perubahan COA & seluruh Periode Akuntansi (Owner & Finance)
    Route::middleware(['role:owner|finance'])->group(function () {
        Route::post('/accounts', [MasterController::class, 'storeAccount'])->name('master.accounts.store');
        Route::put('/accounts/{account}', [MasterController::class, 'updateAccount'])->name('master.accounts.update');
        Route::delete('/accounts/{account}', [MasterController::class, 'deleteAccount'])->name('master.accounts.delete');
        Route::post('/accounts/bulk-delete', [MasterController::class, 'bulkDeleteAccounts'])->name('master.accounts.bulk-delete');

        Route::get('/fiscal-periods', [MasterController::class, 'fiscalPeriods'])->name('master.fiscal-periods');
        Route::post('/fiscal-periods', [MasterController::class, 'storeFiscalPeriod'])->name('master.fiscal-periods.store');
        Route::put('/fiscal-periods/{fiscalPeriod}', [MasterController::class, 'updateFiscalPeriod'])->name('master.fiscal-periods.update');
        Route::delete('/fiscal-periods/{fiscalPeriod}', [MasterController::class, 'deleteFiscalPeriod'])->name('master.fiscal-periods.destroy');
        Route::post('/fiscal-periods/{fiscalPeriod}/reopen', [MasterController::class, 'reopenFiscalPeriod'])->name('master.fiscal-periods.reopen');
    });

    // Penutupan Periode & Saldo Awal (Owner & Finance)
    Route::middleware(['role:owner|finance'])->group(function () {
        Route::get('/period-closing', [PeriodClosingController::class, 'index'])->name('period-closing.index');
        Route::post('/period-closing/execute', [PeriodClosingController::class, 'execute'])->name('period-closing.execute');

        Route::get('/opening-balances', [OpeningBalanceController::class, 'index'])->name('opening-balances.index');
        Route::post('/opening-balances', [OpeningBalanceController::class, 'store'])->name('opening-balances.store');
    });

    Route::get('/audit-trail', [AuditTrailController::class, 'index'])->name('audit-trail.index');

    // Manajemen Akun (Owner & Finance)
    Route::middleware(['role:owner|finance'])->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    });
});
