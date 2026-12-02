@php
    // «Показать неизвестные»: попапы и выгрузки берут те же сделки, что на экране
    $unknown_query = $data['unknown'] ? ['unknown' => 1] : [];

    // ссылка на попап со сделками: значения кодируются так же, как в «Страны и статусы помесячно»
    $enc = fn($v) => $v === 'all' ? 'all' : \Illuminate\Support\Str::replace("/", "_", base64_encode((string) $v));
    $cell_href = fn($country, $status, $partner, $client, $column) => route('dashboard.box.country_status_partner_month', [
        'r1' => $enc($country), 'r2' => $enc($status), 'r3' => $enc($partner), 'r4' => $enc($client), 'column' => $enc($column),
    ] + $unknown_query);
    $money = fn($v) => tools()->cost_normalize(round($v), mode: 'M', precision: 2);
    $quarter_start = fn($column, $loop) => in_array($column, ['01', '04', '07', '10']) && $loop->iteration > 1;

    // ключ сделок без планового месяца — их суммы только в «Итого» строки, страны и таблицы
    $none = \App\Modules\Bitrix\Dashboard\Services\DashboardDataService::UNKNOWN_COLUMN;
    $column_total = array_fill_keys([...$data['columns'], $none], 0);
@endphp
<div class="card mb-0 border-0" report="tbl_country_status_partner__month">
    <div class="border-bottom title-part-padding d-flex justify-content-between align-items-center">
        <h4 class="mb-0">
            <x-ui.icon.regular icon="fa-corner" class="transform-rotate-180 me-2"/>
            Страны, статусы, партнёры и клиенты помесячно
        </h4>

        <div class="d-flex d-print-none">
            <div class="reports ms-3 d-flex align-items-center">
                <a href="{{ route('report-download.tbl_country_status_partner__month', ['mode' => 'pdf'] + $unknown_query) }}" class="ms-2">
                    <x-ui.icon.regular icon="fa-file-pdf" class="ms-2 text-danger fs-1"></x-ui.icon.regular>
                </a>
                <a href="{{ route('report-download.tbl_country_status_partner__month', ['mode' => 'excel'] + $unknown_query) }}" class="ms-2">
                    <x-ui.icon.regular icon="fa-file-excel" class="ms-2 text-success fs-1"></x-ui.icon.regular>
                </a>
            </div>
        </div>
    </div>
    <div class="card-body p-0 text-center text-dark py-4 pt-0 pb-0 fs-6">
        <table class="table table-bordered mb-0 fs-7">
            <thead>
            <tr class="fw-bolder">
                <th class="text-start" rowspan="2">Страна</th>
                <th class="text-start" rowspan="2">Статус</th>
                <th class="text-start" rowspan="2">Партнёр</th>
                <th class="text-start" rowspan="2">Клиент</th>
                @foreach($data['quarters'] as $q)
                    <th colspan="3" @class(["py-1", "bl" => !$loop->first])>{{ $q }} квартал {{ $data['year'] }}</th>
                @endforeach
                <th class="text-end" rowspan="2" style="background: #F0F0F0">Итого</th>
            </tr>
            <tr class="fw-bolder">
                @foreach($data['columns'] as $column)
                    <th @class(["py-1 month", "bl" => $quarter_start($column, $loop)])>{{ $column }}</th>
                @endforeach
            </tr>
            </thead>
            <tbody>
            @forelse($data['matrix'] as $country => $by_status)
                @php
                    // строки страны и высота объединённых ячеек каждого уровня
                    $rows = [];
                    foreach ($by_status as $status => $by_partner) {
                        $status_first = true;
                        $status_span = array_sum(array_map('count', $by_partner));
                        foreach ($by_partner as $partner => $by_client) {
                            $partner_first = true;
                            foreach ($by_client as $client => $by_month) {
                                $rows[] = [
                                    'status' => $status, 'partner' => $partner, 'client' => $client, 'months' => $by_month,
                                    'status_span' => $status_first ? $status_span : 0,
                                    'partner_span' => $partner_first ? count($by_client) : 0,
                                ];
                                $status_first = $partner_first = false;
                            }
                        }
                    }
                    $has_subtotal = count($rows) > 1;
                    $subtotal = array_fill_keys([...$data['columns'], $none], 0);
                @endphp
                @foreach($rows as $row)
                    @php
                        $row_total = 0;
                        if (!empty($row['months'][$none])) {
                            $row_total += $row['months'][$none]['amount'];
                            $subtotal[$none] += $row['months'][$none]['amount'];
                            $column_total[$none] += $row['months'][$none]['amount'];
                        }
                    @endphp
                    <tr>
                        @if($loop->first)
                            <td class="text-start py-1 fw-bolder" rowspan="{{ count($rows) + ($has_subtotal ? 1 : 0) }}">{{ $country }}</td>
                        @endif
                        @if($row['status_span'])
                            <td class="text-start py-1 fw-bolder" rowspan="{{ $row['status_span'] }}">{{ $row['status'] }}</td>
                        @endif
                        @if($row['partner_span'])
                            <td class="text-start py-1" rowspan="{{ $row['partner_span'] }}">{{ $row['partner'] }}</td>
                        @endif
                        <td class="text-start py-1">{{ $row['client'] }}</td>
                        @foreach($data['columns'] as $column)
                            <td @class(["py-1 text-end text-nowrap", "bl" => $quarter_start($column, $loop)]) group="{{ $loop->index < 3 ? 0 : 1 }}">
                                @if(!empty($row['months'][$column]))
                                    @php
                                        $amount = $row['months'][$column]['amount'];
                                        $row_total += $amount;
                                        $subtotal[$column] += $amount;
                                        $column_total[$column] += $amount;
                                    @endphp
                                    <a href="javascript:void(0);" onclick="javascript:box({href: '{{ $cell_href($country, $row['status'], $row['partner'], $row['client'], $column) }}'})" class="p-0">
                                        {{ $money($amount) }}
                                    </a>
                                @endif
                            </td>
                        @endforeach
                        <td class="text-end text-nowrap fw-bolder fs-6" style="background: #F0F0F0">
                            <a href="javascript:void(0);" onclick="javascript:box({href: '{{ $cell_href($country, $row['status'], $row['partner'], $row['client'], 'all') }}'})" class="p-0">
                                {{ $money($row_total) }}
                            </a>
                        </td>
                    </tr>
                @endforeach

                @if($has_subtotal)
                    <tr>
                        <td class="p-1 pe-2 fs-7 text-start fw-bold bg-light-info" colspan="3">Итого по стране</td>
                        @foreach($data['columns'] as $column)
                            <td @class(["p-1 pe-2 fs-7 text-end text-nowrap fw-bold bg-light-info", "bl" => $quarter_start($column, $loop)])>
                                @if($subtotal[$column] > 0)
                                    <a href="javascript:void(0);" onclick="javascript:box({href: '{{ $cell_href($country, 'all', 'all', 'all', $column) }}'})" class="p-0">
                                        {{ $money($subtotal[$column]) }}
                                    </a>
                                @endif
                            </td>
                        @endforeach
                        <td class="p-1 pe-2 fs-5 text-end text-nowrap fw-bold bg-light-info">
                            <a href="javascript:void(0);" onclick="javascript:box({href: '{{ $cell_href($country, 'all', 'all', 'all', 'all') }}'})" class="p-0">
                                {{ $money(array_sum($subtotal)) }}
                            </a>
                        </td>
                    </tr>
                @endif
            @empty
                <tr>
                    <td class="py-6 text-muted" colspan="{{ 5 + count($data['columns']) }}">Сделок с плановыми месяцами в этом периоде нет</td>
                </tr>
            @endforelse
            <tr>
                <td class="text-end p-1" colspan="4" style="background: #F0F0F0"></td>
                @foreach($data['columns'] as $column)
                    <td @class(["text-end text-nowrap fs-6", "bl" => $quarter_start($column, $loop)]) style="font-weight: 600; background: #F0F0F0">
                        <a href="javascript:void(0);" onclick="javascript:box({href: '{{ $cell_href('all', 'all', 'all', 'all', $column) }}'})" class="p-0">
                            {{ $money($column_total[$column]) }}
                        </a>
                    </td>
                @endforeach
                <td class="text-end text-nowrap fs-5" style="font-weight: 600; background: #E5E5E5">
                    <a href="javascript:void(0);" onclick="javascript:box({href: '{{ $cell_href('all', 'all', 'all', 'all', 'all') }}'})" class="p-0">
                        {{ $money(array_sum($column_total)) }}
                    </a>
                </td>
            </tr>
            </tbody>
        </table>
    </div>
</div>

<style>
    div[report='tbl_country_status_partner__month'] td[group='1'] { background: #f4f6ff; }
    div[report='tbl_country_status_partner__month'] .bl { border-left: 2px solid #AAA; }
    /* месяцы одной ширины: свободное место таблицы уходит в колонки партнёра и клиента */
    div[report='tbl_country_status_partner__month'] th.month { width: 90px; min-width: 90px; max-width: 90px; }
</style>
