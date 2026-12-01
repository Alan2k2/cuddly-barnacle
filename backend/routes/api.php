<?php

use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ReportsController;
use App\Http\Middleware\WorkspaceAccess;
use Illuminate\Support\Facades\Route;

Route::middleware(WorkspaceAccess::class)->controller(DocumentController::class)->group(function () {
    Route::get('/workspace', 'workspace');
    Route::get('/types', 'types');
    Route::get('/documents', 'index');
    Route::post('/types/{type}/documents', 'store');
    Route::put('/documents/{id}', 'update')->whereNumber('id');
    Route::post('/documents/{id}/submit', 'submit')->whereNumber('id');
    Route::post('/documents/{id}/cancel', 'cancel')->whereNumber('id');
    Route::post('/documents/{id}/amend', 'amend')->whereNumber('id');
    Route::get('/ledger', 'ledger');
    Route::get('/trial-balance', 'trialBalance');
    Route::get('/stock-balances', 'stockBalances');
});

Route::middleware(WorkspaceAccess::class)->controller(ReportsController::class)->group(function () {
    Route::get('/reports/{report}', 'finance')->whereIn('report', ['profit-loss', 'balance-sheet', 'cash-activity', 'receivables', 'payables']);
    Route::get('/stock-ledger', 'stockLedger');
    Route::get('/reorder-alerts', 'reorderAlerts');
});
