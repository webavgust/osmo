# patch v52 — воронка продаж: блок «3–4 квартал 2027» (страна → статус → партнёр → клиент помесячно) (запрос владельца 02.12.2026)

Ставится поверх v51. Владелец: «на страницу /bitrix/dashboard вниз во всю ширину страницы добавить новый блок
по аналогии с „6 месяцев — Страны и статусы помесячно“. Колонки: страна-статус-партнёр-клиент-сумма по месяцам,
3 и 4 квартал 2027 по месяцам».

## Что поменялось

1. **Блок «3–4 квартал 2027»** внизу `/bitrix/dashboard`, во всю ширину (`col-12`), под «Кварталы» и «6 месяцев».
   Таблица «Страны, статусы, партнёры и клиенты помесячно»:
   - колонки: Страна, Статус, Партнёр, Клиент, месяцы 07–12 под шапками «3 квартал 2027» / «4 квартал 2027»,
     «Итого»; страна, статус и партнёр объединены по строкам (rowspan);
   - под страной с несколькими строками — «Итого по стране», внизу — итоги по месяцам;
   - любая сумма (в том числе итоги) открывает попап «Вывод сделок» — тот же, что у соседних таблиц;
   - значки PDF и Excel в заголовке таблицы;
   - широкая таблица прокручивается внутри карточки.
2. **Данные** — `DashboardDataService::country_status_partner_month(int $year = 2027, array $quarters = [3, 4])`:
   - те же сделки, что в «6 месяцах»: `scopeStatuses()`, без сделок `EXCLUDED_MANAGERS`, суммы в валюте страницы,
     фильтр страницы **не** применяется (как в «Кварталах» и «6 месяцах»);
   - **партнёр** — компания сделки (`crm_company.title`), **клиент** — конечный заказчик
     (`crm_deal_uf.{CrmDealRegistryService::ufCustomer()}`, тот же, что в реестре сделок); пусто → «Не указан»;
   - сделка попадает в месяц, если плановый квартал (`uf_crm_1722255711522`) — `2027q3`/`2027q4`, плановый месяц
     (`uf_crm_1736778153503`) — 07…12 **и** месяц лежит в квартале сделки (`2027q3` + `11` — ошибка ввода, не берётся);
   - сортировка по алфавиту на всех уровнях.
   Период закреплён в значениях по умолчанию; поменять — параметры метода.
3. **Попап** `GET /bitrix/dashboard/box/country_status_partner_month/{r1}/{r2}/{r3}/{r4}/{column}`
   (`dashboard.box.country_status_partner_month`): страна, статус, партнёр, клиент, месяц — base64 с `/` → `_`
   или `all`, как у `country_status_month`.
4. **Выгрузка** `GET /report/download/tbl_country_status_partner__month/{pdf|excel}`
   (`report-download.tbl_country_status_partner__month`):
   - PDF — Snappy (wkhtmltopdf) по тому же компоненту, A3 альбомная, как у соседних таблиц;
   - Excel — PhpSpreadsheet **без шаблона** (шаблон `tbl_two_columns.xlsx` рассчитан на две колонки слева):
     заголовок с периодом и валютой, шапка в две строки (кварталы над месяцами), объединённые страна / статус /
     партнёр, «Итого по стране» голубым, «Итого» серым, суммы — числами (`#,##0`, нули скрыты), закреплены шапка
     и четыре левые колонки. Имя: `tbl-country-status-partner-month-{дата-время}.xlsx|pdf`.
5. **WIKI** `docs/wiki/05-bitrix-deals.md` — блок упомянут в «Посмотреть воронку продаж» и в правилах.

## Файлы

- `app/Modules/Bitrix/Dashboard/Services/DashboardDataService.php` — `country_status_partner_month()`.
- `app/View/Components/Bitrix/Dashboard/TblCountryStatusPartnerMonth.php` (новый).
- `resources/views/components/bitrix/dashboard/tbl_country_status_partner__month.blade.php` (новый).
- `resources/views/themes/metronic/bitrix/dashboard/index.blade.php` — блок внизу страницы.
- `app/Modules/Bitrix/Dashboard/Controllers/DashboardBoxController.php` — `country_status_partner_month()`.
- `app/Modules/Bitrix/Dashboard/Routes/web.php` — маршрут попапа.
- `app/Modules/Pub/Report/Services/ReportDownloadService.php` — `tbl_country_status_partner__month()`.
- `app/Modules/Pub/Report/Controllers/ReportDownloadController.php` — `tbl_country_status_partner__month()`.
- `app/Modules/Pub/Report/Routes/web.php` — маршрут выгрузки.
- `docs/wiki/05-bitrix-deals.md`.

Новых модулей нет, `config/modular.php` не менялся. БД не меняется, миграций нет. Старая тема не правилась.

## Что сделать руками при выкатке

1. `git pull`, `runuser -u www-root -- php artisan view:clear`, `php artisan route:clear`.

## Проверено локально

Локальная база (может отставать от прода): 4 строки — Russia / TCP / ГК «МТ-Интеграция» (ВСМ-400 249.2M,
ТЕХНОМАШ 26.35M, декабрь), Saudi Arabia / TCP / Trafcoo (SFES 27.48M август, General Directorate 35.21M декабрь),
итого 338.24M. Попап ячейки ВСМ-400 / 12 — три сделки на 249 204 800 ₽. Excel открывается, числа и объединения
верные. PDF локально не собирается и у существующих таблиц (нет `/usr/bin/wkhtmltopdf`) — HTML для него строится
без ошибок, проверить файл на проде.

## Чек-лист

- [ ] `/bitrix/dashboard` — внизу карточка «3–4 квартал 2027» во всю ширину, таблица с колонками
      Страна / Статус / Партнёр / Клиент / 07…12 / Итого.
- [ ] Сумма строки = сумме её месяцев; «Итого по стране» = сумме строк страны; нижняя строка = сумме стран.
- [ ] Клик по сумме — попап со сделками, их сумма = сумме в ячейке; клик по «Итого» внизу справа — все сделки блока.
- [ ] Смена валюты в шапке пересчитывает и этот блок.
- [ ] Значок Excel — файл открывается, суммы — числа (суммируются), объединения как на экране.
- [ ] Значок PDF — файл скачивается, A3 альбомная, кириллица читается, таблица влезает в ширину.
- [ ] На 1440 px таблица не ломает страницу — прокрутка внутри карточки.
