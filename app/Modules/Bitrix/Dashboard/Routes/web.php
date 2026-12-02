<?php
use \App\Modules\Bitrix\Dashboard\Controllers\DashboardController;
use \App\Modules\Bitrix\Dashboard\Controllers\DealMovementController;

// отчёт «Движение сделок за год» — отдельный пункт меню, /bitrix/movement (patch v50)
Route::get('/movement', [DealMovementController::class, 'index'])->name('bitrix.movement');
// выгрузка вкладки «Таблица» в Excel / PDF: ?format=xlsx|pdf&year=&at= (patch v51)
Route::get('/movement/export/table', [DealMovementController::class, 'exportTable'])->name('bitrix.movement.export.table');
// выгрузка вкладки «Диаграмма»: POST с видимыми сделками, раскрытыми, периодом и условиями (patch v51)
Route::post('/movement/export/gantt', [DealMovementController::class, 'exportGantt'])->name('bitrix.movement.export.gantt');

Route::group(['prefix' => 'dashboard', 'middleware' => []], function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard.index');

    // старый адрес отчёта «Движение сделок» — 301 на /bitrix/movement с сохранением query (patch v50)
    Route::get('/movement', [\App\Modules\Bitrix\Dashboard\Controllers\DealMovementController::class, 'legacy'])->name('dashboard.movement');

    // boxes
    Route::group(['prefix' => 'box'], function() {
        Route::get('/currency', [\App\Modules\Bitrix\Dashboard\Controllers\DashboardBoxController::class, 'currency'])->name('dashboard.box.currency');
        Route::get('/filter', [\App\Modules\Bitrix\Dashboard\Controllers\DashboardBoxController::class, 'filter'])->name('dashboard.box.filter');
        Route::get('/table/{mode}', [\App\Modules\Bitrix\Dashboard\Controllers\DashboardBoxController::class, 'table'])->name('dashboard.box.table');
        Route::get('/industry_name/{row}/{column}', [\App\Modules\Bitrix\Dashboard\Controllers\DashboardBoxController::class, 'industry_name'])->name('dashboard.box.industry_name');
        Route::get('/country_status_quarter/{r1}/{r2}/{column}', [\App\Modules\Bitrix\Dashboard\Controllers\DashboardBoxController::class, 'country_status_quarter'])->name('dashboard.box.country_status_quarter');
        Route::get('/manager_status_quarter/{r1}/{r2}/{column}', [\App\Modules\Bitrix\Dashboard\Controllers\DashboardBoxController::class, 'manager_status_quarter'])->name('dashboard.box.manager_status_quarter');
        Route::get('/country_status_month/{r1}/{r2}/{column}', [\App\Modules\Bitrix\Dashboard\Controllers\DashboardBoxController::class, 'country_status_month'])->name('dashboard.box.country_status_month');
        Route::get('/country_status_partner_month/{r1}/{r2}/{r3}/{r4}/{column}', [\App\Modules\Bitrix\Dashboard\Controllers\DashboardBoxController::class, 'country_status_partner_month'])->name('dashboard.box.country_status_partner_month');
        Route::get('/status_country_month/{r1}/{r2}/{column}', [\App\Modules\Bitrix\Dashboard\Controllers\DashboardBoxController::class, 'status_country_month'])->name('dashboard.box.status_country_month');

        // продление лицензий (виджет дашборда)
        Route::get('/license_renewal', [\App\Modules\Pub\LicenseKey\Controllers\LicenseKeyBoxController::class, 'renewal'])->name('dashboard.box.license_renewal');
    });

    // components
    Route::group(['prefix' => 'components'], function() {   });
});
