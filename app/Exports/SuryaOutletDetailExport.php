<?php

namespace App\Exports;

use App\Services\OutletConsignmentQuantities;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class SuryaOutletDetailExport implements FromCollection, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles, WithTitle
{
    public function __construct(private readonly Collection $rows)
    {
    }

    public function collection(): Collection
    {
        return $this->rows;
    }

    public function map($row): array
    {
        $values = [
            (string) $row->id_outlet,
            $row->nama_outlet,
            $row->kecamatan,
            $row->sf,
            $row->tap,
            $row->pjp,
            $row->kategori_outlet ?? 'Reguler',
        ];

        foreach (['st_sa', 'st_pv', 'cvm', 'super_seru', 'comsak', 'hot_promo', 'insak', 'renewal_byu', 'biometrik'] as $metric) {
            foreach (['fm1', 'm1', 'mtd', 'gap', 'mom_pct'] as $period) {
                $values[] = $row->{$metric.'_'.$period} ?? 0;
            }
        }

        foreach (array_keys(OutletConsignmentQuantities::COLUMNS) as $column) {
            $values[] = (int) ($row->{$column} ?? 0);
        }

        return $values;
    }

    public function headings(): array
    {
        $headings = ['ID Outlet', 'Nama Outlet', 'Kecamatan', 'SF', 'TAP', 'Hari PJP', 'Kategori Outlet'];
        foreach (['ST SA', 'ST PV', 'CVM', 'Super Seru', 'Comsak', 'Hot Promo', 'Insak', 'Renewal BYU', 'Biometrik'] as $metric) {
            foreach (['FM1', 'M1', 'MTD', 'Gap MoM', '%MoM'] as $period) {
                $headings[] = "{$metric} {$period}";
            }
        }

        foreach (OutletConsignmentQuantities::COLUMNS as $label) {
            $headings[] = 'Titip Jual '.$label;
        }

        return $headings;
    }

    public function title(): string
    {
        return 'Detail Outlet';
    }

    public function styles(Worksheet $sheet): array
    {
        $lastRow = max(1, $this->rows->count() + 1);
        $lastColumn = Coordinate::stringFromColumnIndex(count($this->headings()));
        $sheet->freezePane('H2');
        $sheet->setAutoFilter("A1:{$lastColumn}{$lastRow}");
        $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'C8102E']],
            'alignment' => ['horizontal' => 'center', 'vertical' => 'center'],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        foreach (['L', 'Q', 'V', 'AA', 'AF', 'AK', 'AP', 'AU', 'AZ'] as $column) {
            $sheet->getStyle("{$column}2:{$column}{$lastRow}")->getNumberFormat()->setFormatCode('0.0"%"');
        }
        $sheet->getColumnDimension('A')->setWidth(16);
        foreach (['B' => 28, 'C' => 22, 'D' => 24, 'E' => 18, 'F' => 14, 'G' => 20] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $columnCount = count($this->headings());
        for ($columnIndex = 8; $columnIndex <= $columnCount; $columnIndex++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($columnIndex))->setWidth(13);
        }

        return [];
    }
}
