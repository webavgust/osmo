<?php

namespace App\Modules\Pub\Report\Services;

use App\Modules\Bitrix\Dashboard\Services\DashboardDataService;
use App\Modules\Pub\Company\Repositories\CompanyRepository;
use App\Modules\Pub\Contract\Models\ContractType;
use App\Modules\Pub\Currency\Repository\CurrencyRepository;
use App\Modules\Pub\User\Repositories\UserRepository;
use App\View\Components\Bitrix\Dashboard\TblCountryStatusMonth;
use App\View\Components\Bitrix\Dashboard\TblCountryStatusPartnerMonth;
use App\View\Components\Bitrix\Dashboard\TblCountryStatusQuarter;
use App\View\Components\Bitrix\Dashboard\TblIndustryName;
use App\View\Components\Bitrix\Dashboard\TblManagerStatusQuarter;
use App\View\Components\Bitrix\Dashboard\TblStatusCountryMonth;
use Barryvdh\Snappy\Facades\SnappyPdf as PDF;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReportDownloadService
{
    static $styles = [
        'style__line_outline' => [
            'borders' => [
                'outline' => [
                    'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_MEDIUM,
                    'color' => ['argb' => 'FF000000'],
                ],
            ],
        ],
        'style__line_right' => [
            'borders' => [
                'right' => [
                    'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_MEDIUM,
                    'color' => ['argb' => 'FF000000'],
                ],
            ],
        ],
        'style__cell_padding' => [
            'alignment' => [
                'indent' => 0, // Отступ в "единицах" (примерно 1 мм)
            ],
        ],
        'style__cell_highlight' => [
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => [
                    'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                ]
            ]
        ],
        'style__total' => [
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
            ],
            'font' => [
                'bold' => true,
                'size' => 13,
            ],
        ],
    ];

    public static function specs(string $mode = null)
    {
        $data = ReportSpecService::specs();

        switch ($mode) {
            case "pdf":
                $view = view('pub.report.specs', [
                    'companies' => CompanyRepository::getAll(),
                    'data' => $data,
                    'ignore_layout' => true, // если используете в шаблоне
                ]);
                $sections = $view->renderSections();          // получаем все секции
                $html = $sections['content'] ?? $view->render(); // берем 'content' или весь html как fallback
                $html .= $sections['styles'] ?? '';

                $htmlFinal = view('layouts.layout_pdf', [
                    'html' => $html
                ])->render();

                $tmp = storage_path('temp');
                $snappy = app('snappy.pdf'); // Knp\Snappy\Pdf
                $snappy->setBinary(config('snappy.pdf.binary'));
                $snappy->setTemporaryFolder($tmp);
                $snappy->setOption('enable-local-file-access', true);
                $snappy->setOption('orientation', 'Landscape');
                $snappy->setOption('margin-top', '10mm');
                $snappy->setOption('margin-right', '10mm');
                $snappy->setOption('margin-bottom', '10mm');
                $snappy->setOption('margin-left', '10mm');
                $snappy->setOption('encoding', 'utf-8');

                $out = $snappy->getOutputFromHtml($htmlFinal);

                $filename = 'temp/report-' . date('Ymd-His') . '.pdf';
                Storage::put($filename, $out);

                return $filename;
            default:

                try {

                    $template = $_SERVER["DOCUMENT_ROOT"] . '/../resources/stubs/excel/sales.xlsx';

                    // Проверка существования файла шаблона
                    if (!file_exists($template)) {
                        throw new Exception("Template file not found");
                    }

                    $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader("Xlsx");
                    $spreadsheet = $reader->load($template);
                    $sheet = $spreadsheet->getSheet(0);
                    $sheet->setTitle("Конфигурации. Сводная");

                    $startRow = 3;
                    $iteration = 0;
                    $block_i = 0;

                    foreach ($data as $i => $row) {
                        foreach (['B', 'C', 'D', 'E', 'F', 'G'] as $cell_i => $letter) {
                            if (!empty($row[$cell_i]['cell'])) {
                                $sheet->setCellValue($letter . ($startRow + $iteration), $row[$cell_i]['cell']);
                            }

                            if (!empty($row[$cell_i]['rowspan']) && $row[$cell_i]['rowspan'] > 1) {
                                $startCell = $letter . ($startRow + $iteration);
                                $endCell = $letter . ($startRow + $iteration + $row[$cell_i]['rowspan'] - 1);
                                $sheet->mergeCells($startCell . ':' . $endCell);
                            }

                            $sheet->getStyle($letter . ($startRow + $iteration))->applyFromArray(static::$styles['style__cell_padding']);
                        }

                        if (!empty($row[0])) {
                            $block_i++;
                            $rows = max(1, (!empty($row[0]['rowspan'])) ? $row[0]['rowspan'] : 0);

                            // нарисовать толстую границу по краям $diap
                            $diap = "B" . ($startRow + $iteration) . ":G" . ($startRow + $iteration + $rows - 1);
                            $sheet->getStyle($diap)->applyFromArray(static::$styles['style__line_outline']);
                            if ($block_i % 2 == 0)
                                $sheet->getStyle($diap)->applyFromArray(static::$styles['style__cell_highlight']);
                        }


                        // Получаем текущую высоту (с учетом автоподбора)
                        $rowDimension = $sheet->getRowDimension($startRow + $iteration);
                        $currentHeight = $rowDimension->getRowHeight();

                        if ($currentHeight == -1) {
                            // Форсируем расчет автовысоты
                            $rowDimension->setRowHeight(-1);
                            $currentHeight = max(25, $rowDimension->getRowHeight()); // Не меньше 15pt
                        }

                        // Добавляем отступы (3px сверху + 3px снизу = 4.5pt)
                        $rowDimension->setRowHeight($currentHeight + 4.5);

                        $iteration++;
                    }

                    // Очищаем буфер вывода
                    if (ob_get_length()) {
                        ob_end_clean();
                    }

                    $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, "Xlsx");
                    $filename = 'temp/report-' . date('Ymd-His') . '.xlsx';
                    $writer->save(Storage::path($filename));

                    return $filename;

                    exit;
                } catch (Exception $e) {
                    // Логирование ошибки
                    error_log("Excel generation error: " . $e->getMessage());

                    // Отправка HTTP-кода ошибки
                    http_response_code(500);
                    die("Error generating Excel file: " . $e->getMessage());
                }
        }
    }


    public static function payments(string $mode = null)
    {
        switch ($mode) {
            case "pdf":
                $filter_service = new ReportPaymentFilterService();
                $filter = $filter_service->getFilter();

                $currency_slug = Cache::get('dashboard_currency') ?? "RUB";
                $currency = CurrencyRepository::get($currency_slug);

                $data = ReportService::getPaymentSummary($currency, $filter);

                $view = view('pub.report.payment', [
                    'companies' => CompanyRepository::getAll(),
                    'users' => UserRepository::getAllWithTrashed(),
                    'filter' => $filter,
                    'data' => $data,
                    'currency' => $currency,
                ]);
                $sections = $view->renderSections();          // получаем все секции
                $html = $sections['content'] ?? $view->render(); // берем 'content' или весь html как fallback
                $html .= $sections['styles'] ?? '';


                $htmlFinal = view('layouts.layout_pdf', [
                    'html' => $html
                ])->render();

                $tmp = storage_path('temp');
                $snappy = app('snappy.pdf'); // Knp\Snappy\Pdf
                $snappy->setBinary(config('snappy.pdf.binary'));
                $snappy->setTemporaryFolder($tmp);
                $snappy->setOption('enable-local-file-access', true);
                $snappy->setOption('page-size', 'A3'); // размер листа A3
                $snappy->setOption('orientation', 'Landscape');
                $snappy->setOption('margin-top', '10mm');
                $snappy->setOption('margin-right', '10mm');
                $snappy->setOption('margin-bottom', '10mm');
                $snappy->setOption('margin-left', '10mm');
                $snappy->setOption('encoding', 'utf-8');

                $out = $snappy->getOutputFromHtml($htmlFinal);

                $filename = 'temp/report-' . date('Ymd-His') . '.pdf';
                Storage::put($filename, $out);

                return $filename;

                break;
            default:
                try {
                    $filter_service = new ReportPaymentFilterService();
                    $filter = $filter_service->getFilter();


                    $currency_slug = Cache::get('dashboard_currency') ?? "RUB";
                    $currency = CurrencyRepository::get($currency_slug);

                    $data = ReportService::getPaymentSummary($currency, $filter);

                    $template = $_SERVER["DOCUMENT_ROOT"] . '/../resources/stubs/excel/payments.xlsx';

                    // Проверка существования файла шаблона
                    if (!file_exists($template)) {
                        throw new Exception("Template file not found");
                    }

                    $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader("Xlsx");
                    $spreadsheet = $reader->load($template);
                    $sheet = $spreadsheet->getSheet(0);
                    $sheet->setTitle("Конфигурации. Сводная");

                    $startRow = 4;
                    $iteration = 0;
                    $block_i = 0;

                    $future = $past = $plan = [1 => 0, 2 => 0];

                    foreach ($data as $i => $row) {
                        foreach ([
                                     'B' => 0,
                                     'C' => 1,
                                     'D' => 2,
                                     'E' => 3,
                                     'F' => 12,
                                     'G' => 4,
                                     'H' => 13,
                                     'I' => 7,
                                     'J' => 8,
                                     'K' => 9,
                                     'L' => 10,
                                     'M' => 11,
                                     'N' => 6,
                                 ] as $letter => $cell_i) {
                            if (!empty($row[$cell_i]['cell'])) {

                                // суммы
                                switch ($cell_i) {
                                    case 6:
                                        $past[$row[6]['org']->id] += $row[6]['cell'];
                                        break;
                                    case 7:
                                        $future[$row[7]['org']->id] += $row[7]['cell'];
                                        break;
                                    case 9:
                                        $plan[$row[9]['org']->id] += $row[9]['cell'];
                                        break;
                                }

                                switch ($letter) {
                                    case 'C':
                                        $sheet->setCellValue($letter . ($startRow + $iteration), ContractType::from($row[$cell_i]['cell'])->data()['label']);
                                        break;
                                    case 'F':
                                        if ($row[$cell_i]['cell'])
                                            $sheet->setCellValue($letter . ($startRow + $iteration), 'Да');
                                        break;
                                    case 'J':
                                    case 'L':
                                        $sheet->setCellValue($letter . ($startRow + $iteration), _date($row[$cell_i]['cell'], ['format' => 'Y-m-d']));
                                        break;
                                    default:
                                        $sheet->setCellValue($letter . ($startRow + $iteration), $row[$cell_i]['cell']);
                                }
                            }

                            if (!empty($row[$cell_i]['rowspan']) && $row[$cell_i]['rowspan'] > 1) {
                                $startCell = $letter . ($startRow + $iteration);
                                $endCell = $letter . ($startRow + $iteration + $row[$cell_i]['rowspan'] - 1);
                                $sheet->mergeCells($startCell . ':' . $endCell);
                            }

                            $sheet->getStyle($letter . ($startRow + $iteration))->applyFromArray(static::$styles['style__cell_padding']);
                        }

                        if (!empty($row[0])) {
                            $block_i++;
                            $rows = max(1, (!empty($row[0]['rowspan'])) ? $row[0]['rowspan'] : 0);

                            // нарисовать толстую границу по краям $diap
                            $diap = "B" . ($startRow + $iteration) . ":N" . ($startRow + $iteration + $rows - 1);
                            $sheet->getStyle($diap)->applyFromArray(static::$styles['style__line_outline']);
                            if ($block_i % 2 == 0)
                                $sheet->getStyle($diap)->applyFromArray(static::$styles['style__cell_highlight']);
                        }


                        // Получаем текущую высоту (с учетом автоподбора)
                        $rowDimension = $sheet->getRowDimension($startRow + $iteration);
                        $currentHeight = $rowDimension->getRowHeight();

                        if ($currentHeight == -1) {
                            // Форсируем расчет автовысоты
                            $rowDimension->setRowHeight(-1);
                            $currentHeight = max(30, $rowDimension->getRowHeight()); // Не меньше 15pt
                        }

                        // Добавляем отступы (3px сверху + 3px снизу = 4.5pt)
                        $rowDimension->setRowHeight($currentHeight + 4.5);

                        $iteration++;
                    }

                    $p = $startRow + $iteration;

                    // итого
                    $diap = "A{$p}:H{$p}";
                    $sheet->mergeCells($diap);
                    $sheet->setCellValue("A{$p}", 'OSMOVIEW');
                    $sheet->setCellValue("I{$p}", $future[1] ?? 0);
                    $sheet->setCellValue("K{$p}", $plan[1] ?? 0);
                    $sheet->setCellValue("N{$p}", $past[1] ?? 0);

                    $rowDimension = $sheet->getRowDimension($p);
                    $rowDimension->setRowHeight(30);
                    $sheet->getStyle("A{$p}:K{$p}")->applyFromArray(static::$styles['style__total']);
                    $sheet->getStyle("N{$p}")->applyFromArray(static::$styles['style__total']);

                    // итого 2
                    $iteration++;
                    $p = $startRow + $iteration;
                    $diap = "A{$p}:H{$p}";
                    $sheet->mergeCells($diap);
                    $sheet->setCellValue("A{$p}", 'NEUROLIS');
                    $sheet->setCellValue("I{$p}", $future[2] ?? 0);
                    $sheet->setCellValue("K{$p}", $plan[2] ?? 0);
                    $sheet->setCellValue("N{$p}", $past[2] ?? 0);

                    $rowDimension = $sheet->getRowDimension($p);
                    $rowDimension->setRowHeight(30);
                    $sheet->getStyle("A{$p}:K{$p}")->applyFromArray(static::$styles['style__total']);
                    $sheet->getStyle("N{$p}")->applyFromArray(static::$styles['style__total']);


                    $sheet->removeRow(4);
                    $sheet->removeRow(3);


                    // Очищаем буфер вывода
                    if (ob_get_length()) {
                        ob_end_clean();
                    }

                    $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, "Xlsx");
                    $filename = 'temp/report-' . date('Ymd-His') . '.xlsx';
                    $writer->save(Storage::path($filename));

                    return $filename;

                } catch (Exception $e) {
                    // Логирование ошибки
                    error_log("Excel generation error: " . $e->getMessage());

                    // Отправка HTTP-кода ошибки
                    http_response_code(500);
                    die("Error generating Excel file: " . $e->getMessage());
                }

        }
    }

    public static function tbl_industry_name(string $mode = null)
    {
        switch ($mode) {
            case "pdf":
                $view = (new TblIndustryName())->render();
                $sections = $view->renderSections();          // получаем все секции
                $html = $sections['content'] ?? $view->render(); // берем 'content' или весь html как fallback
                $html .= $sections['styles'] ?? '';

                $htmlFinal = view('layouts.layout_pdf', [
                    'html' => $html
                ])->render();

                $tmp = storage_path('temp');
                $snappy = app('snappy.pdf'); // Knp\Snappy\Pdf
                $snappy->setBinary(config('snappy.pdf.binary'));
                $snappy->setTemporaryFolder($tmp);
                $snappy->setOption('enable-local-file-access', true);
                $snappy->setOption('page-size', 'A3'); // размер листа A3
                $snappy->setOption('orientation', 'Landscape');
                $snappy->setOption('margin-top', '10mm');
                $snappy->setOption('margin-right', '10mm');
                $snappy->setOption('margin-bottom', '10mm');
                $snappy->setOption('margin-left', '10mm');
                $snappy->setOption('encoding', 'utf-8');

                $out = $snappy->getOutputFromHtml($htmlFinal);

                $filename = 'temp/report-' . date('Ymd-His') . '.pdf';
                Storage::put($filename, $out);

                return $filename;

                break;
            default:
                $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N'];
                try {
                    $service = new DashboardDataService();
                    $data = $service->industry_name();

                    $template = $_SERVER["DOCUMENT_ROOT"] . '/../resources/stubs/excel/tbl_one_column.xlsx';

                    // Проверка существования файла шаблона
                    if (!file_exists($template)) {
                        throw new Exception("Template file not found");
                    }

                    $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader("Xlsx");
                    $spreadsheet = $reader->load($template);
                    $sheet = $spreadsheet->getSheet(0);
                    $sheet->setTitle("Cферы деятельности");

                    $rowStart = 2;
                    $columnStart = 2;
                    $iteration = 0;
                    $block_i = 0;
                    $column_total = collect();


                    // Отрисовываем заголовок
                    foreach ($data['columns'] as $column_i => $column) {
                        $letter = $letters[$columnStart + $column_i];
                        $sheet->setCellValue($letter . ($rowStart + $iteration), Str::replace(' ', "\r\n", $column));
                        $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                            'alignment' => [
                                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                            ],
                            'font' => [
                                'bold' => true,
                                'size' => 10,
                            ],
                            'fill' => [
                                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                'startColor' => [
                                    'argb' => 'FFDAE9F8', // Формат ARGB (Alpha + RGB)
                                ]
                            ]
                        ])->getAlignment()->setWrapText(true);

                    }
                    // Колонка итого
                    $letter = $letters[$columnStart + $column_i + 1];
                    $sheet->setCellValue($letter . ($rowStart + $iteration), "Итого");
                    $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 12,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ]);

                    foreach ($data['rows'] as $row) {
                        // если нет данных, пропускаем
                        if ($data['matrix'][$row]->isEmpty()) continue;

                        // смещаем строку
                        $iteration++;

                        // сумма по строке
                        $row_total = 0;

                        // выведем название индустрии
                        $sheet->setCellValue("B" . ($rowStart + $iteration), $row);
                        $sheet->getStyle("B" . ($rowStart + $iteration))->applyFromArray([
                            'alignment' => [
                                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT,
                            ],
                            'font' => [
                                'bold' => true,
                                'size' => 11,
                            ],
                        ]);

                        // выведем колонки
                        foreach ($data['columns'] as $column_i => $column) {
                            // определим букву
                            $letter = $letters[$columnStart + $column_i];

                            // если в ячейке есть значение, то выведем её
                            if (!empty($data['matrix'][$row][$column])) {
                                $row_total += $data['matrix'][$row][$column]['amount'];
                                if (empty($column_total[$column])) $column_total[$column] = 0;

                                // суммируем
                                $column_total[$column] += $data['matrix'][$row][$column]['amount'];

                                // выводим значение
                                $sheet->setCellValue($letter . ($rowStart + $iteration), round($data['matrix'][$row][$column]['amount']));
                                $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                                    'alignment' => [
                                        'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                                    ],
                                    'font' => [
                                        'bold' => false,
                                        'size' => 10,
                                    ],
                                ])->getAlignment()->setWrapText(true);;
                            }
                        }

                        // выводим итого в строке
                        $letter = $letters[$columnStart + $column_i + 1];
                        $sheet->setCellValue($letter . ($rowStart + $iteration), round($row_total));
                        $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                            'alignment' => [
                                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                            ],
                            'font' => [
                                'bold' => true,
                                'size' => 12,
                            ],
                            'fill' => [
                                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                'startColor' => [
                                    'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                                ]
                            ]
                        ]);
                    }

                    // выведем итого
                    $iteration++;


                    foreach ($data['columns'] as $column_i => $column) {
                        // определим букву
                        $letter = $letters[$columnStart + $column_i];

                        // выводим значение
                        $sheet->setCellValue($letter . ($rowStart + $iteration), round($column_total[$column]));
                        $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                            'alignment' => [
                                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                            ],
                            'font' => [
                                'bold' => true,
                                'size' => 12,
                            ],
                            'fill' => [
                                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                'startColor' => [
                                    'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                                ]
                            ]
                        ])->getAlignment()->setWrapText(true);
                    }

                    // выведем общую сумму
                    $letter = $letters[$columnStart + $column_i + 1];
                    $sheet->setCellValue($letter . ($rowStart + $iteration), round($column_total->sum()));
                    $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 12,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFE0E0E0', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ])->getAlignment()->setWrapText(true);


                    // выставим формат
                    $sheet->getStyle("C3:" . $letter . ($rowStart + $iteration))
                        ->getNumberFormat()
                        ->setFormatCode('### ### ### ##0');

                    // Очищаем буфер вывода
                    if (ob_get_length()) {
                        ob_end_clean();
                    }

                    $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, "Xlsx");
                    $filename = 'temp/tbl-industry-name-' . date('Ymd-His') . '.xlsx';
                    $writer->save(Storage::path($filename));

                    return $filename;

                } catch (Exception $e) {
                    // Логирование ошибки
                    error_log("Excel generation error: " . $e->getMessage());

                    // Отправка HTTP-кода ошибки
                    http_response_code(500);
                    die("Error generating Excel file: " . $e->getMessage());
                }

        }
    }

    public static function tbl_country_status__quarter(string $mode = null)
    {
        switch ($mode) {
            case "pdf":
                $view = (new TblCountryStatusQuarter())->render();
                $sections = $view->renderSections();          // получаем все секции
                $html = $sections['content'] ?? $view->render(); // берем 'content' или весь html как fallback
                $html .= $sections['styles'] ?? '';

                $htmlFinal = view('layouts.layout_pdf', [
                    'html' => $html
                ])->render();

                $tmp = storage_path('temp');
                $snappy = app('snappy.pdf'); // Knp\Snappy\Pdf
                $snappy->setBinary(config('snappy.pdf.binary'));
                $snappy->setTemporaryFolder($tmp);
                $snappy->setOption('enable-local-file-access', true);
                $snappy->setOption('page-size', 'A3'); // размер листа A3
                $snappy->setOption('orientation', 'Landscape');
                $snappy->setOption('margin-top', '10mm');
                $snappy->setOption('margin-right', '10mm');
                $snappy->setOption('margin-bottom', '10mm');
                $snappy->setOption('margin-left', '10mm');
                $snappy->setOption('encoding', 'utf-8');

                $out = $snappy->getOutputFromHtml($htmlFinal);

                $filename = 'temp/tbl_country_status__quarter-' . date('Ymd-His') . '.pdf';
                Storage::put($filename, $out);

                return $filename;

                break;
            default:
                $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N'];
                try {
                    $service = new DashboardDataService();
                    $data = $service->country_status_quarter();

                    $template = $_SERVER["DOCUMENT_ROOT"] . '/../resources/stubs/excel/tbl_two_columns.xlsx';

                    // Проверка существования файла шаблона
                    if (!file_exists($template)) {
                        throw new Exception("Template file not found");
                    }

                    $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader("Xlsx");
                    $spreadsheet = $reader->load($template);
                    $sheet = $spreadsheet->getSheet(0);
                    $sheet->setTitle("Страны и статусы поквартально");

                    $rowStart = 2;
                    $columnStart = 3;
                    $iteration = 0;
                    $block_i = 0;
                    $column_total = collect();


                    // Отрисовываем заголовок
                    $sheet->setCellValue("B" . ($rowStart + $iteration), Str::replace(' ', "\r\n", "Страна"));
                    $sheet->setCellValue("C" . ($rowStart + $iteration), Str::replace(' ', "\r\n", "Статус"));

                    foreach ($data['columns'] as $column_i => $column) {
                        $letter = $letters[$columnStart + $column_i];
                        $sheet->setCellValue($letter . ($rowStart + $iteration), Str::replace(' ', "\r\n", $column));
                    }

                    // Колонка итого
                    $letter = $letters[$columnStart + $column_i + 1];
                    $sheet->setCellValue($letter . ($rowStart + $iteration), "Итого");
                    $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 12,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ]);

                    $sheet->getStyle("B2:" . $letters[$columnStart + $column_i] . "2")->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 10,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFDAE9F8', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ])->getAlignment()->setWrapText(true);


                    // отрисовываем матрицу
                    foreach($data['matrix'] as $country => $line1) {
                        $subtotal = collect();
                        foreach($data['columns'] as $column)
                            $subtotal[$column] = 0;

                        $p = 0;
                        foreach($line1 as $status => $line2) {
                            $row_total = 0;
                            $iteration++;
                            $p++;

                            // если первая строка в блоке, то склеим и выведем
                            if($p == 1) {
                                $rowspan = count($line1) - 1;

                                if($rowspan >= 1) {
                                    $startCell = "B" . ($rowStart + $iteration);
                                    $endCell = "B" . ($rowStart + $iteration + $rowspan);
                                   $sheet->mergeCells($startCell . ':' . $endCell);
                                }
                                $sheet->setCellValue("B" . ($rowStart + $iteration), $country);

                                // нарисуем линию
                                $sheet->getStyle("B" . ($rowStart + $iteration + $rowspan) . ":" . $letters[count($data['columns']) + 3]. ($rowStart + $iteration + $rowspan))->applyFromArray([
                                    'borders' => [
                                        'bottom' => [
                                            'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                                            'color' => ['argb' => 'FF000000'], // Черный цвет (можно изменить)
                                        ],
                                    ],
                                ]);
                            }

                            $sheet->setCellValue("C" . ($rowStart + $iteration), $status);







                            // выводим колонки
                            foreach($data['columns'] as $column_i => $column) {
                                // определим букву
                                $letter = $letters[$columnStart + $column_i];
                                if(empty($line2[$column])) continue;

                                // инициализируем переменные
                                $row_total += $line2[$column]['amount'];
                                if(empty($column_total[$column])) $column_total[$column] = 0;
                                $column_total[$column] += $line2[$column]['amount'];
                                $subtotal[$column] += $line2[$column]['amount'];

                                // выводим значение
                                $sheet->setCellValue($letter . ($rowStart + $iteration), round($line2[$column]['amount']));
                            }



                            // выводим итого в строке
                            $letter = $letters[$columnStart + $column_i + 1];
                            $sheet->setCellValue($letter . ($rowStart + $iteration), round($row_total));
                            $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                                'alignment' => [
                                    'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                                ],
                                'font' => [
                                    'bold' => true,
                                    'size' => 12,
                                ],
                                'fill' => [
                                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                    'startColor' => [
                                        'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                                    ]
                                ]
                            ]);

                        }

                    }

                    // выведем общую сумму
                    $iteration++;

                    foreach ($data['columns'] as $column_i => $column) {
                        // определим букву
                        $letter = $letters[$columnStart + $column_i];

                        // выводим значение
                        $sheet->setCellValue($letter . ($rowStart + $iteration), round($column_total[$column] ?? 0));
                        $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                            'alignment' => [
                                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                            ],
                            'font' => [
                                'bold' => true,
                                'size' => 12,
                            ],
                            'fill' => [
                                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                'startColor' => [
                                    'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                                ]
                            ]
                        ])->getAlignment()->setWrapText(true);
                    }

                    $letter = $letters[$columnStart + $column_i + 1];
                    $sheet->setCellValue($letter . ($rowStart + $iteration), round($column_total->sum()));
                    $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 12,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFE0E0E0', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ])->getAlignment()->setWrapText(true);


                    // выставим формат
                    $sheet->getStyle("C3:" . $letter . ($rowStart + $iteration))
                        ->getNumberFormat()
                        ->setFormatCode('### ### ### ##0');


                    // Очищаем буфер вывода
                    if (ob_get_length()) {
                        ob_end_clean();
                    }

                    $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, "Xlsx");
                    $filename = 'temp/tbl-country-status-quarter-' . date('Ymd-His') . '.xlsx';
                    $writer->save(Storage::path($filename));

                    return $filename;

                } catch (Exception $e) {
                    // Логирование ошибки
                    error_log("Excel generation error: " . $e->getMessage());

                    // Отправка HTTP-кода ошибки
                    http_response_code(500);
                    die("Error generating Excel file: " . $e->getMessage());
                }

        }
    }
    public static function tbl_manager_status__quarter(string $mode = null)
    {
        switch ($mode) {
            case "pdf":
                $view = (new TblManagerStatusQuarter())->render();
                $sections = $view->renderSections();          // получаем все секции
                $html = $sections['content'] ?? $view->render(); // берем 'content' или весь html как fallback
                $html .= $sections['styles'] ?? '';

                $htmlFinal = view('layouts.layout_pdf', [
                    'html' => $html
                ])->render();

                $tmp = storage_path('temp');
                $snappy = app('snappy.pdf'); // Knp\Snappy\Pdf
                $snappy->setBinary(config('snappy.pdf.binary'));
                $snappy->setTemporaryFolder($tmp);
                $snappy->setOption('enable-local-file-access', true);
                $snappy->setOption('page-size', 'A3'); // размер листа A3
                $snappy->setOption('orientation', 'Landscape');
                $snappy->setOption('margin-top', '10mm');
                $snappy->setOption('margin-right', '10mm');
                $snappy->setOption('margin-bottom', '10mm');
                $snappy->setOption('margin-left', '10mm');
                $snappy->setOption('encoding', 'utf-8');

                $out = $snappy->getOutputFromHtml($htmlFinal);

                $filename = 'temp/tbl_manager_status__quarter-' . date('Ymd-His') . '.pdf';
                Storage::put($filename, $out);

                return $filename;

                break;
            default:
                $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N'];
                try {
                    $service = new DashboardDataService();
                    $data = $service->manager_status_quarter();

                    $template = $_SERVER["DOCUMENT_ROOT"] . '/../resources/stubs/excel/tbl_two_columns.xlsx';

                    // Проверка существования файла шаблона
                    if (!file_exists($template)) {
                        throw new Exception("Template file not found");
                    }

                    $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader("Xlsx");
                    $spreadsheet = $reader->load($template);
                    $sheet = $spreadsheet->getSheet(0);
                    $sheet->setTitle("Отчёт");

                    $rowStart = 2;
                    $columnStart = 3;
                    $iteration = 0;
                    $block_i = 0;
                    $column_total = collect();


                    // Отрисовываем заголовок
                    $sheet->setCellValue("B" . ($rowStart + $iteration), Str::replace(' ', "\r\n", "Ответственный менеджер"));
                    $sheet->setCellValue("C" . ($rowStart + $iteration), Str::replace(' ', "\r\n", "Статус"));

                    foreach ($data['columns'] as $column_i => $column) {
                        $letter = $letters[$columnStart + $column_i];
                        $sheet->setCellValue($letter . ($rowStart + $iteration), Str::replace(' ', "\r\n", $column));
                    }

                    // Колонка итого
                    $letter = $letters[$columnStart + $column_i + 1];
                    $sheet->setCellValue($letter . ($rowStart + $iteration), "Итого");
                    $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 12,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ]);

                    $sheet->getStyle("B2:" . $letters[$columnStart + $column_i] . "2")->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 10,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFDAE9F8', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ])->getAlignment()->setWrapText(true);


                    // отрисовываем матрицу
                    foreach($data['matrix'] as $country => $line1) {
                        $subtotal = collect();
                        foreach($data['columns'] as $column)
                            $subtotal[$column] = 0;

                        $p = 0;
                        foreach($line1 as $status => $line2) {
                            $row_total = 0;
                            $iteration++;
                            $p++;

                            // если первая строка в блоке, то склеим и выведем
                            if($p == 1) {
                                $rowspan = count($line1) - 1;

                                if($rowspan >= 1) {
                                    $startCell = "B" . ($rowStart + $iteration);
                                    $endCell = "B" . ($rowStart + $iteration + $rowspan);
                                   $sheet->mergeCells($startCell . ':' . $endCell);
                                }
                                $sheet->setCellValue("B" . ($rowStart + $iteration), $country);

                                // нарисуем линию
                                $sheet->getStyle("B" . ($rowStart + $iteration + $rowspan) . ":" . $letters[count($data['columns']) + 3]. ($rowStart + $iteration + $rowspan))->applyFromArray([
                                    'borders' => [
                                        'bottom' => [
                                            'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                                            'color' => ['argb' => 'FF000000'], // Черный цвет (можно изменить)
                                        ],
                                    ],
                                ]);
                            }

                            $sheet->setCellValue("C" . ($rowStart + $iteration), $status);







                            // выводим колонки
                            foreach($data['columns'] as $column_i => $column) {
                                // определим букву
                                $letter = $letters[$columnStart + $column_i];
                                if(empty($line2[$column])) continue;

                                // инициализируем переменные
                                $row_total += $line2[$column]['amount'];
                                if(empty($column_total[$column])) $column_total[$column] = 0;
                                $column_total[$column] += $line2[$column]['amount'];
                                $subtotal[$column] += $line2[$column]['amount'];

                                // выводим значение
                                $sheet->setCellValue($letter . ($rowStart + $iteration), round($line2[$column]['amount']));
                            }



                            // выводим итого в строке
                            $letter = $letters[$columnStart + $column_i + 1];
                            $sheet->setCellValue($letter . ($rowStart + $iteration), round($row_total));
                            $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                                'alignment' => [
                                    'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                                ],
                                'font' => [
                                    'bold' => true,
                                    'size' => 12,
                                ],
                                'fill' => [
                                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                    'startColor' => [
                                        'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                                    ]
                                ]
                            ]);

                        }

                    }

                    // выведем общую сумму
                    $iteration++;

                    foreach ($data['columns'] as $column_i => $column) {
                        // определим букву
                        $letter = $letters[$columnStart + $column_i];

                        // выводим значение
                        $sheet->setCellValue($letter . ($rowStart + $iteration), round($column_total[$column]));
                        $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                            'alignment' => [
                                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                            ],
                            'font' => [
                                'bold' => true,
                                'size' => 12,
                            ],
                            'fill' => [
                                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                'startColor' => [
                                    'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                                ]
                            ]
                        ])->getAlignment()->setWrapText(true);
                    }

                    $letter = $letters[$columnStart + $column_i + 1];
                    $sheet->setCellValue($letter . ($rowStart + $iteration), round($column_total->sum()));
                    $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 12,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFE0E0E0', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ])->getAlignment()->setWrapText(true);


                    // выставим формат
                    $sheet->getStyle("C3:" . $letter . ($rowStart + $iteration))
                        ->getNumberFormat()
                        ->setFormatCode('### ### ### ##0');


                    // Очищаем буфер вывода
                    if (ob_get_length()) {
                        ob_end_clean();
                    }

                    $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, "Xlsx");
                    $filename = 'temp/tbl-manager-status-quarter-' . date('Ymd-His') . '.xlsx';
                    $writer->save(Storage::path($filename));

                    return $filename;

                } catch (Exception $e) {
                    // Логирование ошибки
                    error_log("Excel generation error: " . $e->getMessage());

                    // Отправка HTTP-кода ошибки
                    http_response_code(500);
                    die("Error generating Excel file: " . $e->getMessage());
                }

        }


    }
    public static function tbl_country_status__month(string $mode = null)
    {
        switch ($mode) {
            case "pdf":
                $view = (new TblCountryStatusMonth())->render();
                $sections = $view->renderSections();          // получаем все секции
                $html = $sections['content'] ?? $view->render(); // берем 'content' или весь html как fallback
                $html .= $sections['styles'] ?? '';

                $htmlFinal = view('layouts.layout_pdf', [
                    'html' => $html
                ])->render();

                $tmp = storage_path('temp');
                $snappy = app('snappy.pdf'); // Knp\Snappy\Pdf
                $snappy->setBinary(config('snappy.pdf.binary'));
                $snappy->setTemporaryFolder($tmp);
                $snappy->setOption('enable-local-file-access', true);
                $snappy->setOption('page-size', 'A3'); // размер листа A3
                $snappy->setOption('orientation', 'Landscape');
                $snappy->setOption('margin-top', '10mm');
                $snappy->setOption('margin-right', '10mm');
                $snappy->setOption('margin-bottom', '10mm');
                $snappy->setOption('margin-left', '10mm');
                $snappy->setOption('encoding', 'utf-8');

                $out = $snappy->getOutputFromHtml($htmlFinal);

                $filename = 'temp/tbl_country_status__quarter-' . date('Ymd-His') . '.pdf';
                Storage::put($filename, $out);

                return $filename;

                break;
            default:
                $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N'];
                try {
                    $service = new DashboardDataService();
                    $data = $service->country_status_month();

                    $template = $_SERVER["DOCUMENT_ROOT"] . '/../resources/stubs/excel/tbl_two_columns.xlsx';

                    // Проверка существования файла шаблона
                    if (!file_exists($template)) {
                        throw new Exception("Template file not found");
                    }

                    $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader("Xlsx");
                    $spreadsheet = $reader->load($template);
                    $sheet = $spreadsheet->getSheet(0);
                    $sheet->setTitle("Страны и статусы помесячно");

                    $rowStart = 2;
                    $columnStart = 3;
                    $iteration = 0;
                    $block_i = 0;
                    $column_total = collect();


                    // Отрисовываем заголовок
                    $sheet->setCellValue("B" . ($rowStart + $iteration), Str::replace(' ', "\r\n", "Страна"));
                    $sheet->setCellValue("C" . ($rowStart + $iteration), Str::replace(' ', "\r\n", "Статус"));

                    foreach ($data['columns'] as $column_i => $column) {
                        $letter = $letters[$columnStart + $column_i];
                        $sheet->setCellValue($letter . ($rowStart + $iteration), Str::replace(' ', "\r\n", $column));
                    }

                    // Колонка итого
                    $letter = $letters[$columnStart + $column_i + 1];
                    $sheet->setCellValue($letter . ($rowStart + $iteration), "Итого");
                    $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 12,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ]);

                    $sheet->getStyle("B2:" . $letters[$columnStart + $column_i] . "2")->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 10,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFDAE9F8', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ])->getAlignment()->setWrapText(true);


                    // отрисовываем матрицу
                    foreach($data['matrix'] as $country => $line1) {
                        $subtotal = collect();
                        foreach($data['columns'] as $column)
                            $subtotal[$column] = 0;

                        $p = 0;
                        foreach($line1 as $status => $line2) {
                            $row_total = 0;
                            $iteration++;
                            $p++;

                            // если первая строка в блоке, то склеим и выведем
                            if($p == 1) {
                                $rowspan = count($line1) - 1;

                                if($rowspan >= 1) {
                                    $startCell = "B" . ($rowStart + $iteration);
                                    $endCell = "B" . ($rowStart + $iteration + $rowspan);
                                    $sheet->mergeCells($startCell . ':' . $endCell);
                                }
                                $sheet->setCellValue("B" . ($rowStart + $iteration), $country);

                                // нарисуем линию
                                $sheet->getStyle("B" . ($rowStart + $iteration + $rowspan) . ":" . $letters[count($data['columns']) + 3]. ($rowStart + $iteration + $rowspan))->applyFromArray([
                                    'borders' => [
                                        'bottom' => [
                                            'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                                            'color' => ['argb' => 'FF000000'], // Черный цвет (можно изменить)
                                        ],
                                    ],
                                ]);
                            }

                            $sheet->setCellValue("C" . ($rowStart + $iteration), $status);


                            // выводим колонки
                            foreach($data['columns'] as $column_i => $column) {
                                // определим букву
                                $letter = $letters[$columnStart + $column_i];
                                if(empty($line2[$column])) continue;

                                // инициализируем переменные
                                $row_total += $line2[$column]['amount'];
                                if(empty($column_total[$column])) $column_total[$column] = 0;
                                $column_total[$column] += $line2[$column]['amount'];
                                $subtotal[$column] += $line2[$column]['amount'];

                                // выводим значение
                                $sheet->setCellValue($letter . ($rowStart + $iteration), round($line2[$column]['amount']));
                            }



                            // выводим итого в строке
                            $letter = $letters[$columnStart + $column_i + 1];
                            $sheet->setCellValue($letter . ($rowStart + $iteration), round($row_total));
                            $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                                'alignment' => [
                                    'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                                ],
                                'font' => [
                                    'bold' => true,
                                    'size' => 12,
                                ],
                                'fill' => [
                                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                    'startColor' => [
                                        'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                                    ]
                                ]
                            ]);

                        }

                    }

                    // выведем общую сумму
                    $iteration++;

                    foreach ($data['columns'] as $column_i => $column) {
                        // определим букву
                        $letter = $letters[$columnStart + $column_i];

                        // выводим значение
                        if(!empty($column_total[$column]))
                            $sheet->setCellValue($letter . ($rowStart + $iteration), round($column_total[$column]));
                        $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                            'alignment' => [
                                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                            ],
                            'font' => [
                                'bold' => true,
                                'size' => 12,
                            ],
                            'fill' => [
                                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                'startColor' => [
                                    'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                                ]
                            ]
                        ])->getAlignment()->setWrapText(true);

                        // отрисуем полоски
                        if((int)$column % 3 == 0) {
                            $sheet->getStyle("{$letter}2:{$letter}" . ($rowStart + $iteration))->applyFromArray([
                                'borders' => [
                                    'right' => [
                                        'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                                        'color' => ['argb' => 'FF000000'], // Черный цвет (можно изменить)
                                    ],
                                ],
                            ]);
                        }


                    }

                    $letter = $letters[$columnStart + $column_i + 1];
                    $sheet->setCellValue($letter . ($rowStart + $iteration), round($column_total->sum()));
                    $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 12,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFE0E0E0', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ])->getAlignment()->setWrapText(true);


                    // выставим формат
                    $sheet->getStyle("C3:" . $letter . ($rowStart + $iteration))
                        ->getNumberFormat()
                        ->setFormatCode('### ### ### ##0');


                    // Очищаем буфер вывода
                    if (ob_get_length()) {
                        ob_end_clean();
                    }

                    $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, "Xlsx");
                    $filename = 'temp/tbl-country-status-month-' . date('Ymd-His') . '.xlsx';
                    $writer->save(Storage::path($filename));

                    return $filename;

                } catch (Exception $e) {
                    // Логирование ошибки
                    error_log("Excel generation error: " . $e->getMessage());

                    // Отправка HTTP-кода ошибки
                    http_response_code(500);
                    die("Error generating Excel file: " . $e->getMessage());
                }

        }
    }
    public static function tbl_status_country__month(string $mode = null)
    {
        switch ($mode) {
            case "pdf":
                $view = (new TblStatusCountryMonth())->render();
                $sections = $view->renderSections();          // получаем все секции
                $html = $sections['content'] ?? $view->render(); // берем 'content' или весь html как fallback
                $html .= $sections['styles'] ?? '';

                $htmlFinal = view('layouts.layout_pdf', [
                    'html' => $html
                ])->render();

                $tmp = storage_path('temp');
                $snappy = app('snappy.pdf'); // Knp\Snappy\Pdf
                $snappy->setBinary(config('snappy.pdf.binary'));
                $snappy->setTemporaryFolder($tmp);
                $snappy->setOption('enable-local-file-access', true);
                $snappy->setOption('page-size', 'A3'); // размер листа A3
                $snappy->setOption('orientation', 'Landscape');
                $snappy->setOption('margin-top', '10mm');
                $snappy->setOption('margin-right', '10mm');
                $snappy->setOption('margin-bottom', '10mm');
                $snappy->setOption('margin-left', '10mm');
                $snappy->setOption('encoding', 'utf-8');

                $out = $snappy->getOutputFromHtml($htmlFinal);

                $filename = 'temp/tbl_country_status__quarter-' . date('Ymd-His') . '.pdf';
                Storage::put($filename, $out);

                return $filename;

                break;
            default:
                $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N'];
                try {
                    $service = new DashboardDataService();
                    $data = $service->status_country_month();

                    $template = $_SERVER["DOCUMENT_ROOT"] . '/../resources/stubs/excel/tbl_two_columns.xlsx';

                    // Проверка существования файла шаблона
                    if (!file_exists($template)) {
                        throw new Exception("Template file not found");
                    }

                    $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader("Xlsx");
                    $spreadsheet = $reader->load($template);
                    $sheet = $spreadsheet->getSheet(0);
                    $sheet->setTitle("Статусы и страны помесячно");

                    $rowStart = 2;
                    $columnStart = 3;
                    $iteration = 0;
                    $block_i = 0;
                    $column_total = collect();


                    // Отрисовываем заголовок
                    $sheet->setCellValue("B" . ($rowStart + $iteration), Str::replace(' ', "\r\n", "Страна"));
                    $sheet->setCellValue("C" . ($rowStart + $iteration), Str::replace(' ', "\r\n", "Статус"));

                    foreach ($data['columns'] as $column_i => $column) {
                        $letter = $letters[$columnStart + $column_i];
                        $sheet->setCellValue($letter . ($rowStart + $iteration), Str::replace(' ', "\r\n", $column));
                    }

                    // Колонка итого
                    $letter = $letters[$columnStart + $column_i + 1];
                    $sheet->setCellValue($letter . ($rowStart + $iteration), "Итого");
                    $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 12,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ]);

                    $sheet->getStyle("B2:" . $letters[$columnStart + $column_i] . "2")->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 10,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFDAE9F8', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ])->getAlignment()->setWrapText(true);


                    // отрисовываем матрицу
                    foreach($data['matrix'] as $country => $line1) {
                        $subtotal = collect();
                        foreach($data['columns'] as $column)
                            $subtotal[$column] = 0;

                        $p = 0;
                        foreach($line1 as $status => $line2) {
                            $row_total = 0;
                            $iteration++;
                            $p++;

                            // если первая строка в блоке, то склеим и выведем
                            if($p == 1) {
                                $rowspan = count($line1) - 1;

                                if($rowspan >= 1) {
                                    $startCell = "B" . ($rowStart + $iteration);
                                    $endCell = "B" . ($rowStart + $iteration + $rowspan);
                                    $sheet->mergeCells($startCell . ':' . $endCell);
                                }
                                $sheet->setCellValue("B" . ($rowStart + $iteration), $country);

                                // нарисуем линию
                                $sheet->getStyle("B" . ($rowStart + $iteration + $rowspan) . ":" . $letters[count($data['columns']) + 3]. ($rowStart + $iteration + $rowspan))->applyFromArray([
                                    'borders' => [
                                        'bottom' => [
                                            'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                                            'color' => ['argb' => 'FF000000'], // Черный цвет (можно изменить)
                                        ],
                                    ],
                                ]);
                            }

                            $sheet->setCellValue("C" . ($rowStart + $iteration), $status);


                            // выводим колонки
                            foreach($data['columns'] as $column_i => $column) {
                                // определим букву
                                $letter = $letters[$columnStart + $column_i];
                                if(empty($line2[$column])) continue;

                                // инициализируем переменные
                                $row_total += $line2[$column]['amount'];
                                if(empty($column_total[$column])) $column_total[$column] = 0;
                                $column_total[$column] += $line2[$column]['amount'];
                                $subtotal[$column] += $line2[$column]['amount'];

                                // выводим значение
                                $sheet->setCellValue($letter . ($rowStart + $iteration), round($line2[$column]['amount']));
                            }



                            // выводим итого в строке
                            $letter = $letters[$columnStart + $column_i + 1];
                            $sheet->setCellValue($letter . ($rowStart + $iteration), round($row_total));
                            $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                                'alignment' => [
                                    'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                                ],
                                'font' => [
                                    'bold' => true,
                                    'size' => 12,
                                ],
                                'fill' => [
                                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                    'startColor' => [
                                        'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                                    ]
                                ]
                            ]);

                        }

                    }

                    // выведем общую сумму
                    $iteration++;

                    foreach ($data['columns'] as $column_i => $column) {
                        // определим букву
                        $letter = $letters[$columnStart + $column_i];

                        // выводим значение
                        if(!empty($column_total[$column]))
                            $sheet->setCellValue($letter . ($rowStart + $iteration), round($column_total[$column]));
                        $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                            'alignment' => [
                                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                            ],
                            'font' => [
                                'bold' => true,
                                'size' => 12,
                            ],
                            'fill' => [
                                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                                'startColor' => [
                                    'argb' => 'FFEEEEEE', // Формат ARGB (Alpha + RGB)
                                ]
                            ]
                        ])->getAlignment()->setWrapText(true);

                        // отрисуем полоски
                        if((int)$column % 3 == 0) {
                            $sheet->getStyle("{$letter}2:{$letter}" . ($rowStart + $iteration))->applyFromArray([
                                'borders' => [
                                    'right' => [
                                        'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                                        'color' => ['argb' => 'FF000000'], // Черный цвет (можно изменить)
                                    ],
                                ],
                            ]);
                        }


                    }

                    $letter = $letters[$columnStart + $column_i + 1];
                    $sheet->setCellValue($letter . ($rowStart + $iteration), round($column_total->sum()));
                    $sheet->getStyle($letter . ($rowStart + $iteration))->applyFromArray([
                        'alignment' => [
                            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT,
                        ],
                        'font' => [
                            'bold' => true,
                            'size' => 12,
                        ],
                        'fill' => [
                            'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                            'startColor' => [
                                'argb' => 'FFE0E0E0', // Формат ARGB (Alpha + RGB)
                            ]
                        ]
                    ])->getAlignment()->setWrapText(true);


                    // выставим формат
                    $sheet->getStyle("C3:" . $letter . ($rowStart + $iteration))
                        ->getNumberFormat()
                        ->setFormatCode('### ### ### ##0');


                    // Очищаем буфер вывода
                    if (ob_get_length()) {
                        ob_end_clean();
                    }

                    $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, "Xlsx");
                    $filename = 'temp/tbl-status-country-month-' . date('Ymd-His') . '.xlsx';
                    $writer->save(Storage::path($filename));

                    return $filename;

                } catch (Exception $e) {
                    // Логирование ошибки
                    error_log("Excel generation error: " . $e->getMessage());

                    // Отправка HTTP-кода ошибки
                    http_response_code(500);
                    die("Error generating Excel file: " . $e->getMessage());
                }

        }
    }

    /**
     * Выгрузка таблицы «Страна → статус → партнёр → клиент» помесячно за 3–4 кварталы 2027 (patch v52)
     *
     * @param string|null $mode pdf — PDF (A3 альбомная), иначе Excel
     * @return string путь файла в Storage
     */
    public static function tbl_country_status_partner__month(string $mode = null)
    {
        if ($mode === 'pdf') {
            $view = (new TblCountryStatusPartnerMonth())->render();
            $htmlFinal = view('layouts.layout_pdf', ['html' => $view->render()])->render();

            $snappy = app('snappy.pdf');
            $snappy->setBinary(config('snappy.pdf.binary'));
            $snappy->setTemporaryFolder(storage_path('temp'));
            $snappy->setOption('enable-local-file-access', true);
            $snappy->setOption('page-size', 'A3');
            $snappy->setOption('orientation', 'Landscape');
            foreach (['margin-top', 'margin-right', 'margin-bottom', 'margin-left'] as $margin) {
                $snappy->setOption($margin, '10mm');
            }
            $snappy->setOption('encoding', 'utf-8');

            $filename = 'temp/tbl-country-status-partner-month-' . date('Ymd-His') . '.pdf';
            Storage::put($filename, $snappy->getOutputFromHtml($htmlFinal));

            return $filename;
        }

        $data = DashboardDataService::shared()->country_status_partner_month(unknown: request()->boolean('unknown'));
        $columns = $data['columns'];
        $currency = Cache::get('dashboard_currency') ?? "RUB";

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Q' . implode('-Q', $data['quarters']) . ' ' . $data['year']);

        // колонки: A страна, B статус, C партнёр, D клиент, E… месяцы, последняя — итого
        $col = fn(int $i) => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
        $first_month = 5;
        $total_col = $first_month + count($columns);
        $last = $col($total_col);

        $sheet->setCellValue('A1', 'Страны, статусы, партнёры и клиенты помесячно — '
            . implode(' и ', $data['quarters']) . ' квартал ' . $data['year'] . ', ' . $currency
            . ($data['unknown'] ? '; с неизвестными: Lead, Research, Presentation без даты и с нулевой суммой — в «Итого»' : ''));
        $sheet->mergeCells("A1:{$last}1");
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);

        // шапка в две строки: кварталы над месяцами
        foreach (['Страна', 'Статус', 'Партнёр', 'Клиент'] as $i => $label) {
            $sheet->setCellValue($col($i + 1) . '3', $label);
            $sheet->mergeCells($col($i + 1) . '3:' . $col($i + 1) . '4');
        }
        foreach ($data['quarters'] as $qi => $q) {
            $from = $col($first_month + $qi * 3);
            $sheet->setCellValue($from . '3', $q . ' квартал ' . $data['year']);
            $sheet->mergeCells($from . '3:' . $col($first_month + $qi * 3 + 2) . '3');
        }
        foreach ($columns as $i => $column) {
            $sheet->setCellValueExplicit($col($first_month + $i) . '4', $column, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
        $sheet->setCellValue($last . '3', 'Итого');
        $sheet->mergeCells("{$last}3:{$last}4");
        $sheet->getStyle("A3:{$last}4")->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
            ],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFDAE9F8']],
        ]);

        $line = 5;
        // ключ UNKNOWN_COLUMN — сделки без планового месяца («показать неизвестные»): только в «Итого»
        $none = DashboardDataService::UNKNOWN_COLUMN;
        $column_total = array_fill_keys([...$columns, $none], 0);
        $subtotal_lines = [];

        // объединить ячейку уровня по высоте группы
        $merge = function (string $letter, int $from, int $to) use ($sheet) {
            if ($to > $from) $sheet->mergeCells("{$letter}{$from}:{$letter}{$to}");
        };

        foreach ($data['matrix'] as $country => $by_status) {
            $country_from = $line;
            $subtotal = array_fill_keys([...$columns, $none], 0);
            $sheet->setCellValue("A{$line}", $country);

            foreach ($by_status as $status => $by_partner) {
                $status_from = $line;
                $sheet->setCellValue("B{$line}", $status);

                foreach ($by_partner as $partner => $by_client) {
                    $partner_from = $line;
                    $sheet->setCellValue("C{$line}", $partner);

                    foreach ($by_client as $client => $by_month) {
                        $sheet->setCellValue("D{$line}", $client);
                        $row_total = 0;
                        foreach ($columns as $i => $column) {
                            if (empty($by_month[$column])) continue;
                            $amount = round($by_month[$column]['amount']);
                            $sheet->setCellValue($col($first_month + $i) . $line, $amount);
                            $row_total += $amount;
                            $subtotal[$column] += $amount;
                            $column_total[$column] += $amount;
                        }
                        if (!empty($by_month[$none])) {
                            $amount = round($by_month[$none]['amount']);
                            $row_total += $amount;
                            $subtotal[$none] += $amount;
                            $column_total[$none] += $amount;
                        }
                        $sheet->setCellValue($last . $line, $row_total);
                        $line++;
                    }
                    $merge('C', $partner_from, $line - 1);
                }
                $merge('B', $status_from, $line - 1);
            }

            // строка «Итого по стране» — если у страны больше одной строки, как на странице
            if ($line - $country_from > 1) {
                $sheet->setCellValue("B{$line}", 'Итого по стране');
                $sheet->mergeCells("B{$line}:D{$line}");
                foreach ($columns as $i => $column) {
                    if ($subtotal[$column] > 0) $sheet->setCellValue($col($first_month + $i) . $line, $subtotal[$column]);
                }
                $sheet->setCellValue($last . $line, array_sum($subtotal));
                $subtotal_lines[] = $line;
                $line++;
            }
            $merge('A', $country_from, $line - 1);
        }

        // общий итог по месяцам
        $sheet->setCellValue("A{$line}", 'Итого');
        $sheet->mergeCells("A{$line}:D{$line}");
        foreach ($columns as $i => $column) {
            $sheet->setCellValue($col($first_month + $i) . $line, $column_total[$column]);
        }
        $sheet->setCellValue($last . $line, array_sum($column_total));

        // оформление
        $sheet->getStyle("A3:{$last}{$line}")->getBorders()->getAllBorders()
            ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        $sheet->getStyle("A5:D{$line}")->getAlignment()
            ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP)->setWrapText(true);
        $sheet->getStyle("A5:B{$line}")->getFont()->setBold(true);
        $sheet->getStyle($col($first_month) . "5:{$last}{$line}")->getNumberFormat()->setFormatCode('#,##0;-#,##0;');
        // в «Итого» ноль виден: строка клиента с нулевыми сделками — «0», а не пустая ячейка
        $sheet->getStyle("{$last}5:{$last}{$line}")->getNumberFormat()->setFormatCode('#,##0');
        foreach ($subtotal_lines as $sub) {
            $sheet->getStyle("B{$sub}:{$last}{$sub}")->applyFromArray([
                'font' => ['bold' => true],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFE1F0FF']],
            ]);
        }
        $grey = ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFEEEEEE']];
        $sheet->getStyle("{$last}5:{$last}{$line}")->applyFromArray(['font' => ['bold' => true], 'fill' => $grey]);
        $sheet->getStyle("A{$line}:{$last}{$line}")->applyFromArray(['font' => ['bold' => true], 'fill' => $grey]);

        foreach (['A' => 16, 'B' => 22, 'C' => 30, 'D' => 40] as $letter => $width) {
            $sheet->getColumnDimension($letter)->setWidth($width);
        }
        for ($i = $first_month; $i <= $total_col; $i++) {
            $sheet->getColumnDimension($col($i))->setWidth(14);
        }
        $sheet->freezePane('E5');

        // как в соседних выгрузках: перевод строки, накопленный в буфере, иначе попадёт перед файлом и Excel его не откроет
        if (ob_get_length()) {
            ob_end_clean();
        }

        $filename = 'temp/tbl-country-status-partner-month-' . date('Ymd-His') . '.xlsx';
        \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx')->save(Storage::path($filename));

        return $filename;
    }
}
