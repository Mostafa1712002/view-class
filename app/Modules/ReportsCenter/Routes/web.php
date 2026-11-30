<?php

use App\Modules\ReportsCenter\Controllers\ReportMessageController;
use App\Modules\ReportsCenter\Controllers\ReportPrefsController;
use App\Modules\ReportsCenter\Controllers\ReportsCenterController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'role:super-admin,school-admin'])
    ->prefix('admin/reports-center')->name('admin.reports-center.')
    ->group(function () {
        Route::get('prefs', [ReportPrefsController::class, 'show'])->name('prefs.show');
        Route::put('prefs', [ReportPrefsController::class, 'update'])->name('prefs.update');

        Route::middleware('permission:attendance.notify_parent')->prefix('messages')->name('messages.')->group(function () {
            Route::post('preview', [ReportMessageController::class, 'preview'])->name('preview');
            Route::post('send', [ReportMessageController::class, 'send'])->name('send');
        });

        Route::get('{audience}', [ReportsCenterController::class, 'landing'])->whereIn('audience', ['students', 'teachers'])->name('landing');
        Route::get('{audience}/{report}', [ReportsCenterController::class, 'show'])->whereIn('audience', ['students', 'teachers'])->name('show');
        Route::match(['get', 'post'], '{audience}/{report}/data', [ReportsCenterController::class, 'data'])->whereIn('audience', ['students', 'teachers'])->name('data');
        Route::get('{audience}/{report}/picker', [ReportsCenterController::class, 'picker'])->whereIn('audience', ['students', 'teachers'])->name('picker');
        Route::get('{audience}/{report}/drill/{drill}', [ReportsCenterController::class, 'drill'])->whereIn('audience', ['students', 'teachers'])->name('drill');
    });
