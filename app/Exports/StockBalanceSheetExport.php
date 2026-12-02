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

        return [
            ['STOCK BALANCE SHEET'],
            ['Agent No. ' . ($agent->username ?: $agent->name), null, 'Item Group: ' . $group],
            ['Item Code', 'Description', 'Group', 'Current Stock', 'Lorry Stock'],
            ...$this->report['rows']->map(fn ($row) => [
                $row['code'], $row['description'], $row['group'], $row['current_stock'], null,
            ])->all(),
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
        return ['A' => 16, 'B' => 46, 'C' => 18, 'D' => 15, 'E' => 15];
    }

    public function styles(Worksheet $sheet): array
    {
        $lastRow = $this->report['rows']->count() + 3;
        $footerRow = $lastRow + 1;

        $sheet->mergeCells('A1:E1');
        $sheet->mergeCells('A2:B2');
        $sheet->mergeCells('C2:E2');
        $sheet->mergeCells("A{$footerRow}:E{$footerRow}");
        $sheet->freezePane('A4');
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->getRowDimension(2)->setRowHeight(20);
        $sheet->getRowDimension(3)->setRowHeight(20);
        $sheet->getRowDimension($footerRow)->setRowHeight(18);
        $sheet->getStyle('A1:E1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("A3:E{$lastRow}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'BFC7D1']]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);

        if ($lastRow > 3) {
            $sheet->getStyle("A4:C{$lastRow}")->getAlignment()->setWrapText(true);
            $sheet->getStyle("E4:E{$lastRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFF4CC');
        }

        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd(1, 3)
            ->setPrintArea("A1:E{$lastRow}");
        $sheet->getPageMargins()->setLeft(0.35)->setRight(0.35)->setBottom(0.55);
        $sheet->getHeaderFooter()->setOddFooter('&L' . $this->printedAt() . '&RPage &P of &N');

        return [
            1 => ['font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => '22334A']]],
            2 => ['font' => ['bold' => true, 'color' => ['rgb' => '334155']]],
            3 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '334155']],
            ],
            $footerRow => ['font' => ['size' => 9, 'italic' => true, 'color' => ['rgb' => '475569']]],
        ];
    }

    private function printedAt(): string
    {
        return 'Printed as at ' . $this->report['printedAt'];
    }
}
