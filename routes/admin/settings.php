<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\AnalyticsController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\ConsentLogController;
use App\Http\Controllers\Admin\DomainLogController;
use App\Http\Controllers\Admin\ModuleLogController;
use App\Http\Controllers\Admin\ReportPreviewController;
use App\Http\Controllers\Admin\ReportsController;
use App\Http\Controllers\Admin\SettingsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin Settings, Analytics, Reports, Activity Log routes
|--------------------------------------------------------------------------
| Self-contained route file — wired in bootstrap/app.php via withRouting(then:).
*/

Route::middleware(['web', 'auth', 'admin', 'throttle:admin'])->prefix('admin')->name('admin.')->group(function () {

    // Settings
    Route::get('settings', [SettingsController::class, 'index'])
        ->middleware('permission:settings.view')
        ->name('settings.index');

    Route::post('settings', [SettingsController::class, 'update'])
        ->middleware('permission:settings.manage')
        ->name('settings.update');

    // Send a test email using the saved SMTP settings (Email tab button).
    Route::post('settings/test-email', [SettingsController::class, 'sendTestEmail'])
        ->middleware('permission:settings.manage')
        ->name('settings.test-email');

    // Analytics
    Route::get('analytics', [AnalyticsController::class, 'index'])
        ->middleware('permission:analytics.view')
        ->name('analytics.index');

    // Reports
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('revenue', [ReportsController::class, 'revenue'])
            ->middleware('permission:reports.view')
            ->name('revenue');

        Route::get('customers', [ReportsController::class, 'customers'])
            ->middleware('permission:reports.view')
            ->name('customers');

        Route::get('tickets', [ReportsController::class, 'tickets'])
            ->middleware('permission:reports.view')
            ->name('tickets');

        Route::get('domains', [ReportsController::class, 'domains'])
            ->middleware('permission:reports.view')
            ->name('domains');

        Route::get('hosting', [ReportsController::class, 'hosting'])
            ->middleware('permission:reports.view')
            ->name('hosting');

        Route::get('sales', [ReportsController::class, 'sales'])
            ->middleware('permission:reports.view')
            ->name('sales');

        Route::get('inventory', [ReportsController::class, 'inventory'])
            ->middleware('permission:reports.view')
            ->name('inventory');

        Route::get('preview', [ReportPreviewController::class, 'index'])
            ->middleware('permission:reports.view')
            ->name('preview');

        Route::get('export', [ReportsController::class, 'export'])
            ->middleware('permission:reports.export')
            ->name('export');
    });

    // Activity Log
    Route::get('activity-log', [ActivityLogController::class, 'index'])
        ->middleware('permission:activity.view')
        ->name('activity-log.index');

    // Logs hub — read-only trail pages.
    Route::get('audit-log', [AuditLogController::class, 'index'])
        ->middleware('permission:audit.view')
        ->name('audit-log.index');

    Route::get('module-logs', [ModuleLogController::class, 'index'])
        ->middleware('permission:module_logs.view')
        ->name('module-logs.index');

    Route::get('domain-logs', [DomainLogController::class, 'index'])
        ->middleware('permission:domain_logs.view')
        ->name('domain-logs.index');

    Route::get('consent-log', [ConsentLogController::class, 'index'])
        ->middleware('permission:consent.view')
        ->name('consent-log.index');
});
