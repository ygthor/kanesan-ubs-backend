<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StockBalanceSheetExport extends DefaultValueBinder implements FromArray, WithColumnWidths, WithCustomValueBinder, WithStrictNullComparison, WithStyles, WithTitle
{
    public function __construct(private readonly array $report)
    {
    }

    public function array(): array
    {
        $agent = $this->report['agent'];
        $group = $this->report['group'] !== '' ? $this->report['group'] : 'All groups';
        $layout = $this->buildTableLayout();

        return [
            ['STOCK BALANCE SHEET'],
            ['Agent No. ' . ($agent->username ?: $agent->name), null, 'Item Group: ' . $group],
            ['Item Code', 'Description', 'Group', 'Current Stock', 'Lorry Stock'],
            ...$layout['rows'],
            [$this->printedAt()],
        ];
    }

    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);
            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function title(): string
    {
        return 'Stock Balance Sheet';
    }

    public function columnWidths(): array
    {
        return ['A' => 12, 'B' => 45, 'C' => 12, 'D' => 13, 'E' => 12];
    }

    public function styles(Worksheet $sheet): array
    {
        $layout = $this->buildTableLayout();
        $lastRow = $layout['lastRow'];
        $footerRow = $lastRow + 1;
        $tableCellStyle = [
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '475569']]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ];

        $sheet->mergeCells('A1:E1');
        $sheet->mergeCells('A2:B2');
        $sheet->mergeCells('C2:E2');
        $sheet->mergeCells("A{$footerRow}:E{$footerRow}");
        $sheet->freezePane('A4');
        $sheet->getRowDimension(1)->setRowHeight(20);
        $sheet->getRowDimension(2)->setRowHeight(17);
        $sheet->getRowDimension(3)->setRowHeight(18);
        $sheet->getRowDimension($footerRow)->setRowHeight(16);
        $sheet->getStyle('A1:E1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('C2:E2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle("A3:E{$lastRow}")->applyFromArray($tableCellStyle);
        $sheet->getStyle('D3:E3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        foreach ($layout['dataRanges'] as [$startRow, $endRow]) {
            $sheet->getStyle("A{$startRow}:E{$endRow}")->getFont()->setSize(9.5);
            $sheet->getStyle("A{$startRow}:C{$endRow}")->getAlignment()->setWrapText(true);
            $sheet->getStyle("D{$startRow}:D{$endRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            for ($row = $startRow; $row <= $endRow; $row++) {
                $sheet->getRowDimension($row)->setRowHeight(15);
            }
        }

        foreach ($layout['separatorRows'] as $separatorRow) {
            $sheet->getRowDimension($separatorRow)->setRowHeight(14);
        }

        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToPage(true)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setHorizontalCentered(true)
            ->setRowsToRepeatAtTopByStartAndEnd(1, 3)
            ->setPrintArea("A1:E{$lastRow}");
        $sheet->getPageMargins()
            ->setTop(0.3)
            ->setBottom(0.45)
            ->setLeft(0.25)
            ->setRight(0.25)
            ->setHeader(0.15)
            ->setFooter(0.2);
        $sheet->getHeaderFooter()->setOddFooter('&L' . $this->printedAt() . '&RPage &P of &N');

        return [
            1 => ['font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '1E293B']]],
            2 => ['font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '334155']]],
            3 => [
                'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '2B8AE2']],
            ],
            $footerRow => ['font' => ['size' => 8.5, 'italic' => true, 'color' => ['rgb' => '475569']]],
        ];
    }

    private function buildTableLayout(): array
    {
        $tableRows = [];
        $dataRanges = [];
        $separatorRows = [];
        $previousGroup = null;
        $rangeStart = null;
        $excelRow = 4;

        foreach ($this->report['rows'] as $row) {
            if ($previousGroup !== null && $row['group'] !== $previousGroup) {
                $dataRanges[] = [$rangeStart, $excelRow - 1];
                $tableRows[] = [null, null, null, null, null];
                $separatorRows[] = $excelRow;
                $excelRow++;
                $rangeStart = null;
            }

            if ($rangeStart === null) {
                $rangeStart = $excelRow;
            }

            $tableRows[] = [
                $row['code'],
                $row['description'],
                $row['group'],
                $row['current_stock'],
                null,
            ];
            $previousGroup = $row['group'];
            $excelRow++;
        }

        if ($rangeStart !== null) {
            $dataRanges[] = [$rangeStart, $excelRow - 1];
        }

        return [
            'rows' => $tableRows,
            'dataRanges' => $dataRanges,
            'separatorRows' => $separatorRows,
            'lastRow' => $excelRow - 1,
        ];
    }

    private function printedAt(): string
    {
        return 'Printed as at ' . $this->report['printedAt'];
    }
}
