<?php

use App\Http\Controllers\OpenItemsController;
use App\Http\Controllers\Reports\AgingDocumentsController;
use App\Http\Controllers\Reports\AssetReportsController;
use App\Http\Controllers\Reports\DocumentCreationLogsController;
use App\Http\Controllers\Reports\ReportsController;
use Illuminate\Support\Facades\Route;

Route::prefix('reports')->group(function () {
    Route::get('/trial-balance', [ReportsController::class, 'trialBalance'])->name('reports.trial-balance');
    Route::get('/balance-sheet', [ReportsController::class, 'balanceSheet'])->name('reports.balance-sheet');
    Route::get('/profit-loss', [ReportsController::class, 'profitLoss'])->name('reports.profit-loss');
    Route::get('/statement-of-changes-in-equity', [ReportsController::class, 'statementOfChangesInEquity'])->name('reports.statement-of-changes-in-equity');
    Route::get('/ppn-reconciliation', [ReportsController::class, 'ppnReconciliation'])->name('reports.ppn-reconciliation');
    Route::get('/cash-flow-statement', [ReportsController::class, 'cashFlowStatement'])->name('reports.cash-flow-statement');
    Route::get('/gl-detail', [ReportsController::class, 'glDetail'])->name('reports.gl-detail');
    Route::get('/ar-aging', [ReportsController::class, 'arAging'])->name('reports.ar-aging');
    Route::get('/ap-aging', [ReportsController::class, 'apAging'])->name('reports.ap-aging');
    Route::get('/aging-documents', [AgingDocumentsController::class, 'index'])->name('reports.aging-documents');
    Route::get('/cash-ledger', [ReportsController::class, 'cashLedger'])->name('reports.cash-ledger');
    Route::get('/withholding-recap', [ReportsController::class, 'withholdingRecap'])->name('reports.withholding-recap');
    Route::get('/ar-balances', [ReportsController::class, 'arBalances'])->name('reports.ar-balances');
    Route::get('/ap-balances', [ReportsController::class, 'apBalances'])->name('reports.ap-balances');
    Route::get('/subledger-reconciliation', [ReportsController::class, 'subledgerReconciliation'])->name('reports.subledger-reconciliation');

    Route::get('/document-creation-logs', [DocumentCreationLogsController::class, 'index'])
        ->name('reports.document-creation-logs.index');

    // Open Items Reports (static paths before /{documentType})
    Route::prefix('open-items')->middleware(['permission:reports.open-items'])->group(function () {
        Route::get('/', [OpenItemsController::class, 'index'])->name('reports.open-items.index');
        Route::get('/export/excel', [OpenItemsController::class, 'export'])->name('reports.open-items.export');
        Route::get('/api/data', [OpenItemsController::class, 'getData'])->name('reports.open-items.data');
        Route::get('/api/summary', [OpenItemsController::class, 'getSummary'])->name('reports.open-items.summary');
        Route::get('/{documentType}', [OpenItemsController::class, 'show'])->name('reports.open-items.show');
    });

    // Asset Reports
    Route::prefix('assets')->middleware(['permission:assets.view'])->group(function () {
        Route::get('/', [AssetReportsController::class, 'index'])->name('reports.assets.index');
        Route::get('/register', [AssetReportsController::class, 'assetRegister'])->name('reports.assets.register');
        Route::get('/depreciation-schedule', [AssetReportsController::class, 'depreciationSchedule'])->name('reports.assets.depreciation-schedule');
        Route::get('/disposal-summary', [AssetReportsController::class, 'disposalSummary'])
            ->middleware('permission:assets.disposal.view')
            ->name('reports.assets.disposal-summary');
        Route::get('/movement-log', [AssetReportsController::class, 'movementLog'])
            ->middleware('permission:assets.movement.view')
            ->name('reports.assets.movement-log');
        Route::get('/summary', [AssetReportsController::class, 'summary'])->name('reports.assets.summary');
        Route::get('/aging', [AssetReportsController::class, 'assetAging'])->name('reports.assets.aging');
        Route::get('/low-value', [AssetReportsController::class, 'lowValueAssets'])->name('reports.assets.low-value');
        Route::get('/depreciation-history', [AssetReportsController::class, 'depreciationRunHistory'])
            ->middleware('permission:assets.depreciation.run')
            ->name('reports.assets.depreciation-history');
        Route::post('/data', [AssetReportsController::class, 'getReportData'])->name('reports.assets.data');
    });
});
