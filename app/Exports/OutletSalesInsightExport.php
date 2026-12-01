<?php
namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class OutletSalesInsightExport implements WithMultipleSheets
{
    public function __construct(private readonly array $insight) {}
    public function sheets(): array
    {
        $sheets = [new OutletSalesInsightSheet($this->insight, 'tap')];
        if (!($this->insight['nonPjp'] ?? false)) {
            $sheets[] = new OutletSalesInsightSheet($this->insight, 'sf');
        }
        $sheets[] = new OutletSalesInsightSheet($this->insight, 'district');
        return $sheets;
    }
}
