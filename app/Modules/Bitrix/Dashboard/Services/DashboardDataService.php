<?php

namespace App\Modules\Bitrix\Dashboard\Services;

use App\Modules\Bitrix\CrmCompany\Models\CrmCompany;
use App\Modules\Bitrix\CrmDeal\Models\CrmDeal;
use App\Modules\Bitrix\CrmDeal\Models\CrmDealUf;
use App\Modules\Bitrix\CrmDeal\Repositories\CrmDealRepository;
use App\Modules\Pub\ContractSpecification\Models\ContractSpecificationStatus;
use App\Modules\Pub\Currency\Services\CurrencyService;
use App\Modules\Pub\Payment\Models\Payment;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardDataService
{
    /**
     * Менеджеры, чьи сделки не входят в воронку продаж (patch v40, решение владельца 25.09.2026).
     * Ключ — id пользователя Битрикс24 из assigned_by («[191] Александр Суханов»): имя может смениться
     */
    public const EXCLUDED_MANAGERS = [
        191 => 'Александр Суханов',
        195 => 'Wei Wei',
    ];

    /** Стадии, которые «показать неизвестные» добавляет с нулевой суммой и без плановой даты (запрос владельца 02.12.2026) */
    public const UNKNOWN_STAGES = ['Lead', 'Research', 'Presentation'];

    /** Ключ ячейки матрицы для сделок без планового месяца: такие суммы идут только в «Итого» */
    public const UNKNOWN_COLUMN = 'none';

    private $deals;

    /** Убирать ли сделки EXCLUDED_MANAGERS (patch v40): только для страницы воронки и её выгрузок */
    private bool $exclude;

    /** Валюта пересчёта сумм (patch v30) */
    private string $currency;

    /** Курсы пересчёта: один запрос на экземпляр, а не на каждый пересчёт (ускорение 23.09) */
    private ?array $convert_rates = null;

    /** Результат industry_name(): на странице его берут два компонента (ускорение 23.09) */
    private ?array $industry_name = null;

    /** Общие экземпляры компонентов страницы воронки на время запроса (ускорение 23.09) */
    private static ?\WeakMap $shared = null;

    /**
     * Общий экземпляр для компонентов страницы воронки (ускорение 23.09).
     *
     * Каждый из двенадцати компонентов страницы создавал свой сервис, и каждый
     * заново выбирал и пересчитывал все сделки. Здесь экземпляр один на запрос
     * при той же валюте и том же фильтре страницы — данные те же, что дал бы
     * `new DashboardDataService()`. Привязка к объекту запроса — чтобы
     * долгоживущий процесс не отдал данные прошлого запроса.
     *
     * @return static
     */
    public static function shared(): static
    {
        $request = request();
        $key = (Cache::get('dashboard_currency') ?? "RUB") . '|' . json_encode(DashboardFilterService::getFilter());

        self::$shared ??= new \WeakMap();
        $list = self::$shared[$request] ?? [];

        if (!isset($list[$key])) {
            $list[$key] = new static();
            self::$shared[$request] = $list;
        }

        return $list[$key];
    }

    /**
     * @param string|null $currency валюта пересчёта; null — выбранная на странице воронки (кэш dashboard_currency) или RUB
     * @param bool $filtered false — сделки без фильтра страницы воронки (patch v30: рабочий стол)
     * @param bool|null $exclude убирать сделки EXCLUDED_MANAGERS; null — как $filtered: страница воронки
     *                           убирает, рабочий стол (без фильтра страницы) — нет (patch v40)
     */
    public function __construct(?string $currency = null, bool $filtered = true, ?bool $exclude = null)
    {
        $this->exclude = $exclude ?? $filtered;

        // patch v30: валюта и фильтр задаются снаружи, по умолчанию — как раньше
        $this->currency = $currency ?? Cache::get('dashboard_currency') ?? "RUB";

        // получим срез конвертированных данных
        $deals = $this->withoutExcluded(CrmDealRepository::getFiltered($filtered));

        $this->deals = $this->deals_convert_currency($deals);
    }

    /**
     * Сделка менеджера из EXCLUDED_MANAGERS? (patch v40)
     *
     * @param string|null $assigned_by поле сделки вида «[191] Александр Суханов»
     * @return bool
     */
    public static function isExcluded(?string $assigned_by): bool
    {
        return preg_match('/^\[(\d+)\]/', (string) $assigned_by, $m) === 1
            && isset(static::EXCLUDED_MANAGERS[(int) $m[1]]);
    }

    /**
     * Убрать сделки EXCLUDED_MANAGERS, если этот экземпляр — для страницы воронки (patch v40)
     *
     * @param Collection $deals
     * @return Collection
     */
    public function withoutExcluded($deals)
    {
        if (!$this->exclude) return $deals;

        return $deals->reject(fn($deal) => static::isExcluded($deal->assigned_by));
    }

    public function filter($deals)
    {
        // ускорение 23.09: contains() на Eloquent-коллекции сравнивал модель с каждой
        // сделкой среза через is() — квадрат по числу сделок. is() сверяет ключ, таблицу
        // и соединение; таблица и соединение у всех CrmDeal одни, поэтому хватает ключа
        $keys = [];
        foreach ($this->deals as $item) {
            $keys[$item->getKey()] = true;
        }

        return $deals->filter(function($deal) use ($keys) {
            return isset($keys[$deal->getKey()]);
        });
    }

    public function deals_convert_currency($deals)
    {
        // patch v30: валюта из свойства (задаётся в конструкторе)
        $currency_target = $this->currency;
        // ускорение 23.09: курсы читаются один раз на экземпляр (раньше — на каждый вызов,
        // до полусотни полных выборок currency_rates на одну страницу)
        $convert_rates = $this->convert_rates ??= CurrencyService::getConvertRates();

        $deals->map(function ($item) use ($currency_target, $convert_rates) {
            $item->opportunity_RUB = $item->opportunity * $convert_rates[$item->currency_id][$currency_target];

            // конвертируем доп.поля
            if($currency_target !== 'RUB') {
                $item->uf_crm_1718977752420_RUB = $item->uf_crm_1718977752420 * $convert_rates['RUB'][$currency_target];
                $item->uf_crm_1718977763677_RUB = $item->uf_crm_1718977763677 * $convert_rates['RUB'][$currency_target];
                $item->uf_crm_1723814702122_RUB = $item->uf_crm_1723814702122 * $convert_rates['RUB'][$currency_target];
                $item->uf_crm_1725019324602_RUB = $item->uf_crm_1725019324602 * $convert_rates['RUB'][$currency_target];
            } else {
                $item->uf_crm_1718977752420_RUB = $item->uf_crm_1718977752420;
                $item->uf_crm_1718977763677_RUB = $item->uf_crm_1718977763677;
                $item->uf_crm_1723814702122_RUB = $item->uf_crm_1723814702122;
                $item->uf_crm_1725019324602_RUB = $item->uf_crm_1725019324602;
            }
        });

        return $deals;
    }

    public static function scopeStatuses(Collection $collection)
    {
        return $collection->whereIn('stage_name', [
            'Acceptance tests',
//            'Closing documents',
            'Competition/tender',
            'Execution (POST-PAYMENT)',
            'Invoice + Specification',
            'Lead',
            'Pilot project',
            'Presentation',
            'Research',
            'TCP',
            'Contracting',
        ])
        ->whereNotIn('id', [3])
        ;
    }
    public function sales()
    {
        $deals = $this->scopeStatuses($this->deals);
        return [
            'deals' => $deals,
            'field' => 'opportunity',
            'amount' => $deals->sum('opportunity_RUB')
        ];
    }
    public function licenses()
    {
        $deals = $this->scopeStatuses($this->deals);
        return [
            'deals' => $deals,
            'field' => 'uf_crm_1718977752420',
            'amount' => $deals
                ->sum('uf_crm_1718977752420_RUB')
        ];
    }
    public function services()
    {
        $deals = $this->scopeStatuses($this->deals);
        return [
            'deals' => $deals,
            'field' => 'uf_crm_1718977763677',
            'amount' => $deals
                ->sum('uf_crm_1718977763677_RUB')
        ];
    }
    public function devcost()
    {
        $deals = $this->scopeStatuses($this->deals);
        return [
            'deals' => $deals,
            'field' => 'uf_crm_1723814702122',
            'amount' => $deals
                ->sum('uf_crm_1723814702122_RUB')
        ];
    }
    public function platform()
    {
        $deals = $this->scopeStatuses($this->deals);
        return [
            'deals' => $deals,
            'field' => 'uf_crm_1725019324602',
            'amount' => $deals
                ->sum('uf_crm_1725019324602_RUB')
        ];
    }
    public function servicesRaw()
    {
        $deals = $this->scopeStatuses($this->deals);
        $deals->map(function($item) {
            $item->service_raw = $item->uf_crm_1718977763677_RUB - $item->uf_crm_1723814702122_RUB - $item->uf_crm_1725019324602_RUB;
        });

        return [
            'deals' => $deals,
            'field' => 'service_raw',
            'amount' =>$deals->sum('service_raw')
        ];
    }

    /**
     * Колонки поквартальных таблиц: текущий квартал и следующие, в формате поля Битрикса («2026q3»).
     * Прошедшие кварталы не показываем.
     *
     * @param int $count сколько кварталов, включая текущий
     * @return array ['2026q3', '2026q4', '2027q1', '2027q2']
     */
    public static function quarterColumns(int $count = 4): array
    {
        $start = Carbon::now()->startOfQuarter();

        return array_map(
            fn($i) => ($date = $start->copy()->addQuarters($i))->year . 'q' . $date->quarter,
            range(0, max(1, $count) - 1)
        );
    }

    public function country_status_quarter()
    {
        // получим все deals
        $deals = $this->withoutExcluded(CrmDeal::all());
        $deals = $this->scopeStatuses($deals);
        $deals = $this->deals_convert_currency($deals);

        // ускорение 23.09: связи одним запросом на все сделки, а не запросом на каждую;
        // грузим тем же сделкам, что читает цикл ниже, — с ненулевой суммой
        $deals->filter(fn($deal) => $deal->opportunity_RUB)->load(['crm_company.companyUf', 'dealUf']);

        $matrix = [];
        $columns = static::quarterColumns();
        foreach ($deals as $deal) {
            if(!$deal->opportunity_RUB) continue;

            $country = $deal->crm_company?->companyUf?->uf_crm_1719404976291 ?? "Неизвестно";
            $quarter = $deal->dealUf?->uf_crm_1722255711522 ?? null;
            $status = $deal->stage_name;

            if(!in_array($quarter, $columns)) continue;

            if(empty($matrix[$country]))
                $matrix[$country] = [];

            if(empty($matrix[$country][$status]))
                $matrix[$country][$status] = [];


            if(empty($matrix[$country][$status][$quarter]))
                $matrix[$country][$status][$quarter] = [
                    'deals' => [],
                    'amount' => 0
                ];
            $matrix[$country][$status][$quarter]['deals'][] = $deal;
            $matrix[$country][$status][$quarter]['amount'] += $deal->opportunity_RUB;
        }

        $matrix = collect($matrix)->sortKeys();
        return ['matrix' => $matrix, 'columns' => $columns];
    }

    public function industry_name()
    {
        // ускорение 23.09: на странице таблицу и график строят по одному и тому же результату
        if ($this->industry_name !== null) return $this->industry_name;

        $arIndustries = CrmCompany::pluck('industry_name')->unique()->sort();

        $arData = collect();
        foreach($arIndustries as $industry) {
            $deals = CrmDeal::whereHas('customer', function($builder) use ($industry) {
                $builder->where('industry_name', $industry);
            })
            ->where('opportunity', '>', 0)
            ->get();

            $deals = $this->filter($deals);
            $deals = $this->scopeStatuses($deals);
            $deals = $this->deals_convert_currency($deals);

            $arData[$industry] =  $deals->groupBy('assigned_by_name');
        }

        // Без сферы
        $deals = CrmDeal::whereHas('customer', function($builder) {
            $builder->whereNull('industry_name');
        })
        ->where('opportunity', '>', 0)
        ->get();

        $deals = $this->filter($deals);
        $deals = $this->scopeStatuses($deals);
        $deals = $this->deals_convert_currency($deals);

        $arData["Неизвестно"] =  $deals->groupBy('assigned_by_name');



        // сформируем матрицу
        $columns = $arData->flatMap->keys()->unique()->sort();
        $rows = $arData->keys()->unique()->sort();

        $matrix = collect();
        foreach($rows as $row) {
            $matrix[$row] = collect();

            foreach($columns as $column) {
                if(!empty($arData[$row][$column])) {
                    $matrix[$row][$column] = [
                        'deals' => $arData[$row][$column],
                        'amount' => $arData[$row][$column]->sum('opportunity_RUB')
                    ];
                }
            }
        }


        return $this->industry_name = ['matrix' => $matrix, 'rows' => $rows, 'columns' => $columns->values()];
    }

    public function manager_status_quarter()
    {
        // получим все deals
        $deals = $this->withoutExcluded(CrmDeal::all());
        $deals = $this->scopeStatuses($deals);
        $deals = $this->deals_convert_currency($deals);

        // ускорение 23.09: dealUf одним запросом на все сделки, а не запросом на каждую;
        // грузим тем же сделкам, что читает цикл ниже, — с ненулевой суммой
        $deals->filter(fn($deal) => $deal->opportunity_RUB)->load('dealUf');

        $matrix = [];
        $columns = static::quarterColumns();
        foreach ($deals as $deal) {
            if(!$deal->opportunity_RUB) continue;

            $manager = $deal->manager ?? "Неизвестно";
            $quarter = $deal->dealUf?->uf_crm_1722255711522 ?? null;
            $status = $deal->stage_name;

            if(!in_array($quarter, $columns)) continue;

            if(empty($matrix[$manager]))
                $matrix[$manager] = [];

            if(empty($matrix[$manager][$status]))
                $matrix[$manager][$status] = [];


            if(empty($matrix[$manager][$status][$quarter]))
                $matrix[$manager][$status][$quarter] = [
                    'deals' => [],
                    'amount' => 0
                ];
            $matrix[$manager][$status][$quarter]['deals'][] = $deal;
            $matrix[$manager][$status][$quarter]['amount'] += $deal->opportunity_RUB;
        }

        $matrix = collect($matrix);
        $matrix = collect($matrix)->sortKeys();


        return ['matrix' => $matrix, 'columns' => $columns];
    }


    /**
     * Суммы сделок: страна → статус → плановый месяц
     *
     * @param int $months сколько месяцев от текущего (patch v30: раньше всегда 6)
     * @return array ['matrix' => Collection, 'columns' => ['09', '10', …]]
     */
    public function country_status_month(int $months = 6)
    {
        // получим все deals
        $deals = $this->withoutExcluded(CrmDeal::all());
        $deals = $this->scopeStatuses($deals);
        $deals = $this->deals_convert_currency($deals);

        // ускорение 23.09: связи одним запросом на все сделки, а не запросом на каждую;
        // грузим тем же сделкам, что читает цикл ниже, — с ненулевой суммой
        $deals->filter(fn($deal) => $deal->opportunity_RUB)->load(['crm_company.companyUf', 'dealUf']);

        $matrix = [];


        $start = Carbon::now()->startOfMonth();
        $monthsCount = max(1, $months) - 1;

        $columns = [];
        $quarter = [];
        $year_months = [];

        for ($i = 0; $i <= $monthsCount; $i++) {
            $date = $start->copy()->addMonths($i);
            $columns[] = $date->format('m');
            $quarter[] = $date->format('Y') . 'q' . $date->quarter;
            $year_months[] = $date->format('Y-m');
        }


        $quarter = collect($quarter)->unique()->toArray();

        foreach ($deals as $deal) {
            if(!$deal->opportunity_RUB) continue;

            $country = $deal->crm_company?->companyUf?->uf_crm_1719404976291 ?? "Неизвестно";
            $month = $deal->dealUf?->uf_crm_1736778153503 ?? null;
            $status = $deal->stage_name;

            if(!in_array($month, $columns)) continue;
            if(!in_array($deal->dealUf?->uf_crm_1722255711522, $quarter)) continue;

            // patch v30: при периоде от 11 месяцев номер месяца встречается в двух годах —
            // если месяц лежит в квартале сделки, сверяем и год (на 3–10 месяцах ничего не меняет)
            if(preg_match('/^(\d{4})q([1-4])$/', (string) $deal->dealUf?->uf_crm_1722255711522, $q)
                && (int) ceil((int) $month / 3) === (int) $q[2]
                && !in_array($q[1] . '-' . sprintf('%02d', (int) $month), $year_months)) continue;


            if(empty($matrix[$country]))
                $matrix[$country] = [];

            if(empty($matrix[$country][$status]))
                $matrix[$country][$status] = [];


            if(empty($matrix[$country][$status][$month]))
                $matrix[$country][$status][$month] = [
                    'deals' => [],
                    'amount' => 0
                ];
            $matrix[$country][$status][$month]['deals'][] = $deal;
            $matrix[$country][$status][$month]['amount'] += $deal->opportunity_RUB;
        }

        $matrix = collect($matrix)->sortKeys();

        return ['matrix' => $matrix, 'columns' => $columns];
    }
    /**
     * Суммы сделок: страна → статус → партнёр → клиент → плановый месяц за выбранные кварталы года.
     *
     * Партнёр — компания сделки в Битриксе, клиент — конечный заказчик (текстовое поле сделки).
     * Сделка попадает в месяц, если её плановый квартал и плановый месяц лежат в периоде.
     *
     * Режим «показать неизвестные» ($unknown): сделки UNKNOWN_STAGES попадают и с нулевой суммой, и без плановой
     * даты (квартал пуст или «не выбрано») — такие лежат в ячейке UNKNOWN_COLUMN и видны только в «Итого».
     *
     * @param int $year год периода
     * @param array $quarters номера кварталов, по порядку
     * @param bool $unknown показать неизвестные
     * @return array ['matrix' => Collection, 'columns' => ['07', …, '12'], 'year' => 2027, 'quarters' => [3, 4], 'unknown' => bool]
     */
    public function country_status_partner_month(int $year = 2027, array $quarters = [3, 4], bool $unknown = false)
    {
        $deals = $this->withoutExcluded(CrmDeal::all());
        $deals = $this->scopeStatuses($deals);
        $deals = $this->deals_convert_currency($deals);

        // сделка без суммы нужна только в режиме «неизвестные» и только на ранних стадиях
        $is_open = fn($deal) => $unknown && in_array($deal->stage_name, static::UNKNOWN_STAGES, true);
        $deals = $deals->filter(fn($deal) => $deal->opportunity_RUB || $is_open($deal));
        $deals->load(['crm_company.companyUf', 'dealUf']);

        // колонки — месяцы выбранных кварталов, ключ квартала в формате поля Битрикса («2027q3»)
        $columns = [];
        $quarter_keys = [];
        foreach ($quarters as $q) {
            $quarter_keys[] = $year . 'q' . $q;
            for ($m = ($q - 1) * 3 + 1; $m <= $q * 3; $m++) {
                $columns[] = sprintf('%02d', $m);
            }
        }

        $customer_field = \App\Modules\Bitrix\CrmDeal\Services\CrmDealRegistryService::ufCustomer();

        $matrix = [];
        foreach ($deals as $deal) {
            $quarter = $deal->dealUf?->uf_crm_1722255711522;
            $month = $deal->dealUf?->uf_crm_1736778153503;

            if (in_array($quarter, $quarter_keys, true)) {
                if (in_array($month, $columns, true)) {
                    // месяц должен лежать в квартале сделки: «2027q3» + «11» — ошибка ввода, не ноябрь 2027
                    if ((int) ceil((int) $month / 3) !== (int) substr($quarter, -1)) continue;
                } elseif ($is_open($deal) && static::isEmptyPlan($month)) {
                    // квартал наш, месяц не выбран
                    $month = static::UNKNOWN_COLUMN;
                } else {
                    continue;
                }
            } elseif ($is_open($deal) && static::isEmptyPlan($quarter)) {
                // плановая дата не заполнена
                $month = static::UNKNOWN_COLUMN;
            } else {
                continue;
            }

            $country = $deal->crm_company?->companyUf?->uf_crm_1719404976291 ?: "Неизвестно";
            $status = $deal->stage_name;
            // в Битриксе названия бывают с HTML-сущностями («АО &quot;НИИК&quot;») — Blade экранировал бы их второй раз
            $partner = trim(html_entity_decode((string) $deal->crm_company?->title, ENT_QUOTES)) ?: "Не указан";
            $client = trim(html_entity_decode((string) $deal->dealUf?->{$customer_field}, ENT_QUOTES)) ?: "Не указан";

            $matrix[$country][$status][$partner][$client][$month] ??= ['deals' => [], 'amount' => 0];
            $matrix[$country][$status][$partner][$client][$month]['deals'][] = $deal;
            $matrix[$country][$status][$partner][$client][$month]['amount'] += $deal->opportunity_RUB;
        }

        // сортировка по всем уровням, чтобы строки шли по алфавиту
        ksort($matrix);
        foreach ($matrix as &$by_status) {
            ksort($by_status);
            foreach ($by_status as &$by_partner) {
                ksort($by_partner);
                foreach ($by_partner as &$by_client) ksort($by_client);
                unset($by_client);
            }
            unset($by_partner);
        }
        unset($by_status);

        return ['matrix' => collect($matrix), 'columns' => $columns, 'year' => $year, 'quarters' => $quarters, 'unknown' => $unknown];
    }

    /**
     * Плановый квартал или месяц не заполнен? В Битриксе пустое поле приходит как null, «» или «не выбрано»
     *
     * @param string|null $value
     * @return bool
     */
    public static function isEmptyPlan(?string $value): bool
    {
        $value = mb_strtolower(trim((string) $value));

        return $value === '' || $value === 'не выбрано';
    }

    public function status_country_month()
    {
        // получим все deals
        $deals = $this->withoutExcluded(CrmDeal::all());
        $deals = $this->scopeStatuses($deals);
        $deals = $this->deals_convert_currency($deals);

        // ускорение 23.09: связи одним запросом на все сделки, а не запросом на каждую;
        // грузим тем же сделкам, что читает цикл ниже, — с ненулевой суммой
        $deals->filter(fn($deal) => $deal->opportunity_RUB)->load(['crm_company.companyUf', 'dealUf']);

        $matrix = [];


        $start = Carbon::now()->startOfMonth();
        $monthsCount = 5;

        $columns = [];
        $quarter = [];

        for ($i = 0; $i <= $monthsCount; $i++) {
            $date = $start->copy()->addMonths($i);
            $columns[] = $date->format('m');
            $quarter[] = $date->format('Y') . 'q' . $date->quarter;
        }

        $quarter = collect($quarter)->unique()->toArray();

        foreach ($deals as $deal) {
            if(!$deal->opportunity_RUB) continue;

            $country = $deal->crm_company?->companyUf?->uf_crm_1719404976291 ?? "Неизвестно";
            $status = $deal->stage_name;

            $month = $deal->dealUf?->uf_crm_1736778153503 ?? null;

            if(!in_array($month, $columns)) continue;
            if(!in_array($deal->dealUf?->uf_crm_1722255711522, $quarter)) continue;


            if(empty($matrix[$status]))
                $matrix[$status] = [];

            if(empty($matrix[$status][$country]))
                $matrix[$status][$country] = [];


            if(empty($matrix[$status][$country][$month]))
                $matrix[$status][$country][$month] = [
                    'deals' => [],
                    'amount' => 0
                ];
            $matrix[$status][$country][$month]['deals'][] = $deal;
            $matrix[$status][$country][$month]['amount'] += $deal->opportunity_RUB;
        }

        $matrix = collect($matrix)->sortKeys();

        return ['matrix' => $matrix, 'columns' => $columns];
    }

    public static function temp__table()
    {
        $builder = CrmCompany::where('id', '>', 0);
        $companies = $builder->get();


        $i = 0;
        foreach($companies as $company) {
            $grid[$i] = []; // строка


            $country = $company->companyUf?->uf_crm_1719404976291 ?? "Неизвестно";
            $company_title = $company->title ?? '?';
//            $reponsibles = $company->deals->pluck('assigned_by')->unique()->join('<br/>');

            $uf = CrmDealUf::where('uf_crm_1717755645', $company->title)->get();
            $responsibles = [];
            foreach($uf as $once) {
                if(!empty($once->deal->assigned_by))
                    $responsibles[] = $once->deal->assigned_by;
            }

            $responsibles = implode("<br/>", array_unique($responsibles));


            $grid[$i][0] = ['rowspan' => 1, 'cell' => $country, 'system' => $country];
            $grid[$i][1] = ['rowspan' => 1, 'cell' => $company_title, 'system' => $company_title];
            $grid[$i][2] = ['rowspan' => 1, 'cell' => $company->created_by_name, 'system' => $company->created_by_name];
            $grid[$i][3] = ['rowspan' => 1, 'cell' => $responsibles, 'system' => $responsibles];
//

            $i++;
        }

        // Sort the grid by 'cell' values of the first 9 columns
        usort($grid, function($a, $b) {
            for ($i = 0; $i <= 1; $i++) {
                $cellA = $a[$i]['cell'] ?? '';
                $cellB = $b[$i]['cell'] ?? '';
                if ($cellA < $cellB) return -1;
                if ($cellA > $cellB) return 1;
            }
            return 0; // If all first 9 cells are equal
        });


        // склеим колонки
        // Merge rows based on consecutive identical 'system' values
        for ($col = 0; $col <= 1; $col++) {
            $count = 1; // Count of consecutive rows
            $countRows = count($grid);
            for ($row = 1; $row < $countRows; $row++) {
                if (!empty($grid[$row - 1][$col]['system']) && $grid[$row][$col]['system'] === $grid[$row - 1][$col]['system']) {
                    $count++;
                } else {
                    if ($count > 1) {
                        // Set rowspan for the first occurrence
                        $grid[$row - $count][$col]['rowspan'] = $count;
                        // Set other occurrences to null
                        for ($j = 1; $j < $count; $j++) {
                            $grid[$row - $j][$col] = null;
                        }
                    }
                    $count = 1; // Reset count for new value
                }
            }
            // Check for the last group
            if ($count > 1) {
                $grid[$row - $count][$col]['rowspan'] = $count;
                for ($j = 1; $j < $count; $j++) {
                    $grid[$row - $j][$col] = null;
                }
            }
        }

        return $grid;
    }

    public function anna_text()
    {
        // получим все deals
        $deals = $this->withoutExcluded(CrmDeal::all());
        $deals = $this->scopeStatuses($deals);
        $deals = $this->deals_convert_currency($deals);

        $arStatus = [];
        foreach($deals as $deal) {
            if(empty($arStatus[$deal->stage_name]))
                $arStatus[$deal->stage_name] = 0;
            $arStatus[$deal->stage_name] += $deal->opportunity_RUB;
        }

        ksort($arStatus);



        dd($arStatus, array_sum($arStatus));
    }
}
