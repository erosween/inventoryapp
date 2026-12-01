<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class OutletSalesInsightSheet implements FromArray, WithHeadings, WithTitle, WithStyles
{
    private array $rows;

    public function __construct(private readonly array $insight, private readonly string $type)
    {
        $rows = match ($type) {
            'tap' => array_merge($insight['tapRows'], $insight['clusters']),
            'sf' => $insight['sfRows'],
            default => $insight['districtRows'],
        };
        $this->rows = [];
        foreach (collect($rows)->groupBy('partition') as $partition => $items) {
            if ($partition !== '') {
                $this->rows[] = ['divider' => ($type === 'sf' ? 'TAP · ' : 'Cluster · ').$partition];
            }
            array_push($this->rows, ...$items->all());
        }
        $this->rows[] = $insight['grand'] + ['grand' => true];
    }

    public function title(): string
    {
        return match ($this->type) {'tap' => 'Summary TAP', 'sf' => 'Summary Sales Force', default => 'Summary Kecamatan'};
    }

    public function headings(): array
    {
        $area = match ($this->type) {'tap' => 'TAP', 'sf' => 'Sales Force', default => 'Kecamatan'};
        $nonPjp = $this->insight['nonPjp'] ?? false;
        $groups = [$area, $nonPjp ? 'Outlet' : 'PJP'];
        $periods = ['', ''];
        foreach ($this->insight['groups'] as $group) {
            $groups[] = $group['label'];
            array_push($groups, '', '', '', '', '');
            array_push($periods, 'FM-1', 'M-1', 'MTD', 'MoM', '%MoM', 'Rate');
        }
        $consignment = $this->insight['consignmentColumns'] ?? [];
        if ($consignment) {
            $unit = ($this->insight['mode'] ?? 'active') === 'transactions' ? 'Qty Serial' : 'Jumlah Outlet';
            array_push($groups, 'Titip Jual Terkini · '.$unit, ...array_fill(0, count($consignment) - 1, ''));
            array_push($periods, ...array_values($consignment));
        }
        return [
            [$this->title().' · '.(($this->insight['mode'] ?? 'active') === 'transactions' ? 'Transaksi' : 'Outlet Aktif')],
            [$nonPjp ? 'Outlet Non-PJP dengan CVM FM-1 > 0. Rate = MTD ÷ jumlah outlet dalam daftar.' : 'PJP = jumlah outlet terjadwal. Rate = MTD ÷ jumlah outlet PJP di wilayah.'],
            $groups,
            $periods,
        ];
    }

    public function array(): array
    {
        return array_map(function (array $row): array {
            if (isset($row['divider'])) return [$row['divider']];
            $values = [$row['area'], $row['pjp']];
            foreach ($this->insight['groups'] as $metric => $_) {
                $fm1 = $row['values'][$metric]['fm1'];
                $m1 = $row['values'][$metric]['m1'];
                $mtd = $row['values'][$metric]['mtd'];
                array_push(
                    $values,
                    $fm1,
                    $m1,
                    $mtd,
                    $mtd - $m1,
                    $m1 > 0 ? ($mtd / $m1) - 1 : null,
                    $row['pjp'] > 0 ? $mtd / $row['pjp'] : null,
                );
            }
            foreach ($this->insight['consignmentColumns'] ?? [] as $column => $label) {
                $values[] = $row['consignment'][$column] ?? 0;
            }
            return $values;
        }, $this->rows);
    }

    public function styles(Worksheet $sheet): array
    {
        $metricEnd = 2 + count($this->insight['groups']) * 6;
        $columnCount = $metricEnd + count($this->insight['consignmentColumns'] ?? []);
        $lastColumn = Coordinate::stringFromColumnIndex($columnCount);
        $end = 4 + count($this->rows);
        $sheet->mergeCells('A1:'.$lastColumn.'1');
        $sheet->mergeCells('A2:'.$lastColumn.'2');
        $sheet->mergeCells('A3:A4');
        $sheet->mergeCells('B3:B4');
        foreach (array_keys($this->insight['groups']) as $index => $_) {
            $first = Coordinate::stringFromColumnIndex(3 + $index * 6);
            $last = Coordinate::stringFromColumnIndex(8 + $index * 6);
            $sheet->mergeCells($first.'3:'.$last.'3');
            $momPercent = Coordinate::stringFromColumnIndex(7 + $index * 6);
            $rate = Coordinate::stringFromColumnIndex(8 + $index * 6);
            $sheet->getStyle($momPercent.'5:'.$momPercent.$end)->getNumberFormat()->setFormatCode('0.0%');
            $sheet->getStyle($rate.'5:'.$rate.$end)->getNumberFormat()->setFormatCode('0.0%');
        }
        if ($columnCount > $metricEnd) {
            $first = Coordinate::stringFromColumnIndex($metricEnd + 1);
            $sheet->mergeCells($first.'3:'.$lastColumn.'3');
        }
        $sheet->freezePane('C5');
        $sheet->setAutoFilter('A4:'.$lastColumn.$end);
        $sheet->getColumnDimension('A')->setWidth(28);
        $sheet->getColumnDimension('B')->setWidth(14);
        for ($column = 3; $column <= $columnCount; $column++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setWidth(13);
        }
        $sheet->getStyle('A3:'.$lastColumn.'4')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'C8102E']],
            'alignment' => ['horizontal' => 'center', 'vertical' => 'center'],
        ]);
        $sheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true)->setSize(15);
        $sheet->getStyle('A2:'.$lastColumn.'2')->getFont()->getColor()->setRGB('667085');
        $sheet->getStyle('A'.$end.':'.$lastColumn.$end)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => '174E95']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'EAF3FF']],
        ]);
        foreach ($this->rows as $index => $row) {
            if (isset($row['divider'])) {
                $line = 5 + $index;
                $sheet->getStyle("A{$line}:{$lastColumn}{$line}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '344054']],
                ]);
            }
        }
        return [];
    }
}
