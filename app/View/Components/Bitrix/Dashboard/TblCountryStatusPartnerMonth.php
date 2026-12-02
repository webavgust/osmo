<?php

namespace App\View\Components\Bitrix\Dashboard;

use App\Modules\Bitrix\Dashboard\Services\DashboardDataService;
use App\Modules\Pub\Currency\Repository\CurrencyRepository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\Component;

/**
 * Таблица «Страна → статус → партнёр → клиент» помесячно за 3–4 кварталы 2027 года
 */
class TblCountryStatusPartnerMonth extends Component
{
    /**
     * @return View
     */
    public function render(): View
    {
        $service = DashboardDataService::shared();
        $currency_target = Cache::get('dashboard_currency') ?? "RUB";
        $currency = CurrencyRepository::get($currency_target);

        $data = $service->country_status_partner_month();

        return view('components.bitrix.dashboard.tbl_country_status_partner__month', [
            'currency' => $currency,
            'data' => $data,
        ]);
    }
}
