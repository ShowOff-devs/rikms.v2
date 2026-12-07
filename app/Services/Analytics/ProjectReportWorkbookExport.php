<?php

namespace App\Services\Analytics;

use App\Http\Resources\ProjectReportAnalyticsRecordResource;
use App\Models\Agency;
use App\Models\Research;
use App\Support\DocumentTypes;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\Common\Entity\Sheet;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class ProjectReportWorkbookExport
{
    private const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const DATA_HEADER_ROW = 6;

    private const BUDGET_FIELDS = [
        'allotted_budget' => 'Total Allotted Budget',
        'released_amount' => 'Total Released Amount',
        'obligated_amount' => 'Total Obligated Amount',
        'utilized_amount' => 'Total Utilized Amount',
    ];

    public function __construct(private readonly ProjectReportAnalyticsService $analytics) {}

    public function download(Request $request, array $filters, ?int $agencyId): BinaryFileResponse
    {
        $generatedAt = now();
        $regional = $agencyId === null;
        $overview = $this->analytics->overview($filters, $agencyId, allowAgencyFilter: $regional, includeAgencies: $regional);
        abort_if($overview['summary']['total_reports'] > 1_048_576 - self::DATA_HEADER_ROW, 422, 'Too many reports for an Excel worksheet. Narrow the filters or export as CSV.');

        $directory = storage_path('framework');
        $options = new Options;
        $options->setTempFolder($directory);
        $options->DEFAULT_ROW_STYLE = $this->style();
        $options->DEFAULT_ROW_HEIGHT = 14;
        $options->SHOULD_CREATE_NEW_SHEETS_AUTOMATICALLY = false;
        $writer = new Writer($options);

        $path = tempnam($directory, 'report-xlsx-');
        if ($path === false) {
            throw new RuntimeException('Could not reserve a file for the project report workbook.');
        }

        try {
            $writer->openToFile($path);
            try {
                $this->writeSummary(
                    $writer,
                    $overview,
                    $regional ? ($this->filteredAgencyName($filters) ?? 'All agencies') : (string) $request->user()->agency?->name,
                    $generatedAt->toIso8601String(),
                    $filters,
                    $regional,
                );
                $table = $this->writeReportData($writer, $request, $filters, $agencyId, $overview['agencies'] ?? []);
            } finally {
                $writer->close();
            }

            if ($regional && $table !== null) {
                app(ProjectReportWorkbookTable::class)->add($path, ...$table);
            }

            clearstatcache(true, $path);

            return response()->download(
                $path,
                ($regional ? '' : 'agency-').'project-report-analytics-'.$generatedAt->format('Y-m-d').'.xlsx',
                ['Content-Type' => self::MIME, 'Cache-Control' => 'private, no-store'],
            )->deleteFileAfterSend();
        } catch (Throwable $exception) {
            unlink($path);

            throw $exception;
        }
    }

    private function filteredAgencyName(array $filters): ?string
    {
        return isset($filters['agency_id']) ? Agency::query()->find($filters['agency_id'])?->name : null;
    }

    private function writeSummary(Writer $writer, array $overview, string $agency, string $generatedAt, array $filters, bool $regional): void
    {
        $sheet = $writer->getCurrentSheet()->setName('Summary');
        $sheet->setSheetView((new SheetView)->setShowGridLines(false));
        $sheet->setColumnWidth(2.83, 1);
        $sheet->setColumnWidth(43, 2);
        $sheet->setColumnWidth(36, 3);
        $sheet->setColumnWidth(16, 4);

        $this->writeTitle($writer, 'Summary', 3);
        $writer->addRow($this->row(['Agency', $agency]));
        $writer->addRow($this->row(['Exported at', $generatedAt]));
        $writer->addRow($this->row(['Matching report records', $overview['summary']['total_reports']]));
        if ($regional) {
            $writer->addRow($this->row(['Logical report series', $overview['summary']['counting']['logical_report_count']]));
            $writer->addRow($this->row(['Report versions', $overview['summary']['counting']['research_version_count']]));
            $writer->addRow($this->row(['Budget totals use report versions. Cumulative values can repeat across periods.']));
        }
        $writer->addRow($this->row([]));

        $header = $this->headerStyle();
        $money = $this->style()->setFormat('"₱"#,##0.00');
        $percentage = $this->style()->setFormat('0.00%');
        $writer->addRow($this->row(['Budget', 'Value'], $header));

        $summary = $overview['summary'];
        foreach (self::BUDGET_FIELDS as $key => $label) {
            $writer->addRow($this->row([$label, $this->number($summary['total_'.$key])], styles: [1 => $money]));
        }
        $writer->addRow($this->row(['Remaining Balance (Comparable Reports)', $this->number($summary['total_remaining_balance'])], styles: [1 => $money]));
        $writer->addRow($this->row(['Utilization (Comparable Reports)', $this->number($summary['overall_utilization_percentage'], 100)], styles: [1 => $percentage]));
        $writer->addRow($this->row(['Reports With Both Allotted and Utilized Amounts', $summary['reports_with_comparable_budget']]));
        $writer->addRow($this->row(['Reports Missing Financial Data', $summary['reports_without_financial_data']]));

        foreach ([
            'Report Type' => 'report_type',
            'Report Completeness' => 'completeness',
            'Workflow Status' => 'workflow_status',
            'Physical Accomplishment' => 'accomplishment',
        ] as $label => $key) {
            $writer->addRow($this->row([]));
            $writer->addRow($this->row([$label, 'Report Count', 'Share of Reports'], $header));
            foreach ($overview['status'][$key] as $item) {
                $writer->addRow($this->row([
                    Str::headline($item['key']),
                    $item['count'],
                    $this->number($item['percentage'], 100),
                ], styles: [2 => $percentage]));
            }
        }

        $writer->addRow($this->row([]));
        $writer->addRow($this->row(['Active Filters', 'Value'], $header));
        $activeFilters = Arr::except($filters, ['sort', 'direction', 'page', 'per_page']);
        if (($activeFilters['count_mode'] ?? null) === 'versions') {
            unset($activeFilters['count_mode']);
        }
        $activeFilters = array_filter($activeFilters, fn ($value) => filled($value));
        if ($activeFilters === []) {
            $writer->addRow($this->row([$regional ? 'All available reports' : 'All available agency reports']));
        }
        foreach ($activeFilters as $key => $value) {
            $writer->addRow($this->row([
                $key === 'count_mode' ? 'Headline Count Basis' : Str::headline($key),
                match ($key) {
                    'count_mode' => 'Logical Report Series',
                    'agency_id' => $agency,
                    default => (string) $value,
                },
            ]));
        }
    }

    private function writeReportData(Writer $writer, Request $request, array $filters, ?int $agencyId, array $agencies): ?array
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent()->setName('Report Data');
        $sheet->setSheetView((new SheetView)->setShowGridLines(false)
            ->setFreezeRow(self::DATA_HEADER_ROW + 1)->setFreezeColumn('D'));
        $sheet->setPrintTitleRows('$1:$'.self::DATA_HEADER_ROW);
        $headers = [
            'Report ID' => 16, 'Title' => 58, 'Agency' => 38, 'Report Type' => 36,
            'Year' => 11, 'Reporting Period' => 22, 'Workflow Status' => 22, 'Completeness' => 19,
            'Completeness %' => 22, 'Accomplishment %' => 24, 'Accomplishment Status' => 29,
            'Allotted Budget (PHP)' => 26, 'Released Amount (PHP)' => 27, 'Obligated Amount (PHP)' => 28,
            'Utilized Amount (PHP)' => 26, 'Utilization %' => 19,
        ];
        $regional = $agencyId === null;
        if ($regional) {
            $headers += ['Period Start' => 17, 'Period End' => 17, 'Remaining Balance (PHP)' => 28];
        }
        $sheet->setColumnWidth(2.83, 1);
        foreach (array_values($headers) as $index => $width) {
            $sheet->setColumnWidth($width, $index + 2);
        }

        $this->writeTitle($writer, 'Report Data', count($headers));
        $writer->addRow($this->row(['One row per matching report record. Blank amounts and percentages were not reported or could not be calculated.']));
        $writer->addRow($this->row(array_keys($headers), $this->headerStyle()));

        $money = $this->style()->setFormat('#,##0.00');
        $percentage = $this->style()->setFormat('0.00%');
        $styles = [8 => $percentage, 9 => $percentage, 11 => $money, 12 => $money, 13 => $money, 14 => $money, 15 => $percentage];
        if ($regional) {
            $date = $this->style()->setFormat('yyyy-mm-dd');
            $styles += [16 => $date, 17 => $date, 18 => $money];
            $this->writeAgencyComparison($writer, $agencies);
            [$par, $parColumns] = $this->openFinancialSheet($writer, 'PAR Financials', periodAmounts: true);
            [$terminal, $terminalColumns] = $this->openFinancialSheet($writer, 'Terminal Financials', periodAmounts: false);
        }

        foreach ($this->analytics->lazyExportRecords($filters, $agencyId, allowAgencyFilter: $regional, includeProject: $regional) as $research) {
            $record = (new ProjectReportAnalyticsRecordResource($research))->resolve($request);
            $budget = $record['budget'];
            $values = [
                (string) $record['research_id'],
                $record['title'],
                $record['agency']['name'] ?? null,
                Str::headline($record['report_type']),
                $record['publication_year'],
                $record['reporting_period'],
                Str::headline($record['workflow_status']),
                Str::headline($record['completeness']['classification']),
                $this->number($record['completeness']['percentage'], 100),
                $this->number($record['accomplishment']['physical_accomplishment_percentage'], 100),
                Str::headline($record['accomplishment']['classification']),
                $this->number($budget['allotted_budget']),
                $this->number($budget['released_amount']),
                $this->number($budget['obligated_amount']),
                $this->number($budget['utilized_amount']),
                $this->number($budget['utilization_percentage'], 100),
            ];

            if ($regional) {
                $values[] = $research->reportDetail?->period_start_date;
                $values[] = $research->reportDetail?->period_end_date;
                $values[] = $this->number($budget['remaining_balance']);
            }
            $writer->setCurrentSheet($sheet);
            $writer->addRow($this->row($values, styles: $styles));
            if ($regional) {
                $isPar = $record['report_type'] === DocumentTypes::PROJECT_ACCOMPLISHMENT;
                $writer->setCurrentSheet($isPar ? $par : $terminal);
                $this->writeFinancialRecord($writer, $research, $record, $isPar);
            }
        }

        if ($regional) {
            $par->setAutoFilter(new AutoFilter(1, self::DATA_HEADER_ROW, $parColumns, $par->getWrittenRowCount()));
            $terminal->setAutoFilter(new AutoFilter(1, self::DATA_HEADER_ROW, $terminalColumns, $terminal->getWrittenRowCount()));

            return [array_keys($headers), self::DATA_HEADER_ROW, $sheet->getWrittenRowCount()];
        }

        $sheet->setAutoFilter(new AutoFilter(1, self::DATA_HEADER_ROW, count($headers), $sheet->getWrittenRowCount()));

        return null;
    }

    private function writeAgencyComparison(Writer $writer, array $agencies): void
    {
        $headers = ['Agency', 'Report Versions', 'Complete', 'Incomplete', 'Comparable Reports', 'Allotted (PHP)',
            'Released (PHP)', 'Obligated (PHP)', 'Utilized (PHP)', 'Comparable Balance (PHP)', 'Comparable Utilization %'];
        $sheet = $this->openSchedule($writer, 'Agency Comparison', $headers, 'Comparable reports have both allotted and utilized amounts.');
        $sheet->setColumnWidth(42, 2);
        $money = $this->style()->setFormat('#,##0.00');
        $percentage = $this->style()->setFormat('0.00%');
        foreach ($agencies as $agency) {
            $writer->addRow($this->row([
                $agency['agency_name'], $agency['report_count'], $agency['complete_count'], $agency['incomplete_count'],
                $agency['reports_with_comparable_budget'], $this->number($agency['allotted_budget']),
                $this->number($agency['released_amount']), $this->number($agency['obligated_amount']),
                $this->number($agency['utilized_amount']), $this->number($agency['remaining_balance']),
                $this->number($agency['utilization_percentage'], 100),
            ], styles: [5 => $money, 6 => $money, 7 => $money, 8 => $money, 9 => $money, 10 => $percentage]));
        }
        $sheet->setAutoFilter(new AutoFilter(1, self::DATA_HEADER_ROW, count($headers), $sheet->getWrittenRowCount()));
    }

    /** @return array{Sheet, int} */
    private function openFinancialSheet(Writer $writer, string $name, bool $periodAmounts): array
    {
        $basis = $periodAmounts ? 'Cumulative ' : '';
        $headers = ['Report ID', 'Report Title', 'Agency', 'Project Code', 'Project Title', 'Reporting Period',
            'Period Start', 'Period End', 'Financial As Of', 'Workflow Status', $basis.'Allotted (PHP)',
            $basis.'Released (PHP)', $basis.'Obligated (PHP)', $basis.'Utilized (PHP)', 'Remaining Balance (PHP)', 'Utilization %'];
        if ($periodAmounts) {
            array_push($headers, 'Period Allotted (PHP)', 'Period Released (PHP)', 'Period Obligated (PHP)', 'Period Utilized (PHP)');
        }
        $note = $periodAmounts
            ? 'Each row shows one PAR version. Period and cumulative amounts have separate columns. Do not sum cumulative amounts across periods.'
            : 'Each row shows one Terminal Report version and its reported financial amounts. Blank amounts were not reported.';
        $sheet = $this->openSchedule($writer, $name, $headers, $note);
        $sheet->setColumnWidth(56, 3, 6);
        $sheet->setColumnWidth(34, 4);

        return [$sheet, count($headers)];
    }

    private function openSchedule(Writer $writer, string $name, array $headers, string $note): Sheet
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent()->setName($name);
        $sheet->setSheetView((new SheetView)->setShowGridLines(false)
            ->setFreezeRow(self::DATA_HEADER_ROW + 1)->setFreezeColumn('D'));
        $sheet->setPrintTitleRows('$1:$'.self::DATA_HEADER_ROW);
        $sheet->setColumnWidth(2.83, 1);
        $sheet->setColumnWidthForRange(28, 2, count($headers) + 1);
        $this->writeTitle($writer, $name, count($headers));
        $writer->addRow($this->row([$note]));
        $writer->addRow($this->row($headers, $this->headerStyle()));

        return $sheet;
    }

    private function writeFinancialRecord(Writer $writer, Research $research, array $record, bool $periodAmounts): void
    {
        $detail = $research->reportDetail;
        $project = $research->projectReportSeries?->project;
        $budget = $record['budget'];
        $values = [
            (string) $research->id, $research->title, $record['agency']['name'] ?? null, $project?->project_code, $project?->title,
            $detail?->reporting_period, $detail?->period_start_date, $detail?->period_end_date, $detail?->financial_as_of_date,
            Str::headline($record['workflow_status']),
            $this->number($budget['allotted_budget']), $this->number($budget['released_amount']),
            $this->number($budget['obligated_amount']), $this->number($budget['utilized_amount']),
            $this->number($budget['remaining_balance']), $this->number($budget['utilization_percentage'], 100),
        ];
        if ($periodAmounts) {
            array_push($values, $this->number($detail?->period_allotted_budget), $this->number($detail?->period_released_amount),
                $this->number($detail?->period_obligated_amount), $this->number($detail?->period_utilized_amount));
        }

        $date = $this->style()->setFormat('yyyy-mm-dd');
        $money = $this->style()->setFormat('#,##0.00');
        $styles = array_fill_keys([10, 11, 12, 13, 14, 16, 17, 18, 19], $money);
        $writer->addRow($this->row($values, styles: $styles + [6 => $date, 7 => $date, 8 => $date, 15 => $this->style()->setFormat('0.00%')]));
    }

    private function writeTitle(Writer $writer, string $sheetName, int $columns): void
    {
        $rule = $this->style()->setBorder(new Border(new BorderPart(Border::BOTTOM, 'FFD5DFEF', Border::WIDTH_THIN)));
        $title = (clone $rule)->setFontSize(14)->setFontBold()->setFontColor('1E3A8A');
        $writer->addRow($this->row([]));
        $writer->addRow($this->row(['Project Report Analytics', ...array_fill(0, $columns - 1, null)], $rule, [0 => $title])->setHeight(21));
        $writer->addRow($this->row([$sheetName]));
        $writer->addRow($this->row([]));
    }

    private function row(array $values, ?Style $rowStyle = null, array $styles = []): Row
    {
        $cells = [Cell::fromValue(null)];
        foreach ($values as $index => $value) {
            $style = $styles[$index] ?? $rowStyle;
            // Report titles and filter values must always remain literal text in Excel.
            $cells[] = is_string($value) && $value !== ''
                ? new StringCell($value, $style)
                : Cell::fromValue($value, $style);
        }

        return new Row($cells);
    }

    private function style(): Style
    {
        return (new Style)->setFontName('Helvetica Neue')->setFontSize(10)
            ->setCellVerticalAlignment(CellVerticalAlignment::CENTER);
    }

    private function headerStyle(): Style
    {
        return $this->style()->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('FF1E3A8A')
            ->setCellAlignment(CellAlignment::CENTER);
    }

    private function number(mixed $value, int $scale = 1): ?float
    {
        return is_numeric($value) ? (float) $value / $scale : null;
    }
}
