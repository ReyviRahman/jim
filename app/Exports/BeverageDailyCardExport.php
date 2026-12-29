<?php

namespace App\Exports;

use App\Models\Beverage;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

final class BeverageDailyCardExport implements FromArray, WithEvents, WithStrictNullComparison, WithTitle
{
    private const COLUMNS = [
        'date' => 'Tanggal', 'product' => 'Nama produk', 'invoiceBoxes' => 'Invoice (dus)', 'invoice' => 'Invoice (pcs)', 'manual' => 'Restock manual',
        'price' => 'Harga / pcs', 'fridgeOpen' => 'Awal kulkas', 'taken' => 'Ambil stok', 'available' => 'Total kulkas', 'sold' => 'Terjual',
        'revenue' => 'Penjualan (Rp)', 'operational' => 'Operasional', 'returned' => 'Kembali ke gudang', 'fridgeAdjustment' => 'Koreksi kulkas',
        'fridge' => 'Akhir kulkas', 'warehouseOpen' => 'Awal gudang', 'warehouseAdjustment' => 'Koreksi gudang',
        'warehouse' => 'Akhir gudang', 'boxes' => 'Dus utuh',
    ];

    public function __construct(private Beverage $product, private array $card) {}

    public function title(): string
    {
        return 'Kartu Stok Harian';
    }

    public function array(): array
    {
        $size = $this->product->isi_per_dus;
        $rows = [
            ['KARTU STOK HARIAN   /   '.$this->card['start'].'  s.d.  '.$this->card['end'].'   •   WIB'],
            ['Isi per dus: '.($size ? $size.' pcs' : 'belum diatur').'   •   Satuan stok: pcs   •   Kolom kosong berarti data tidak tersedia.'],
            ['Stok masuk mengikuti tanggal penerimaan. Penjualan dan operasional mengikuti tanggal transaksi. Harga per pcs kosong jika tidak ada penjualan atau harga beragam.'],
            array_values(self::COLUMNS),
        ];
        foreach ($this->card['rows'] as $day) {
            $day['date'] = Date::dateTimeToExcel(new \DateTimeImmutable($day['date']));
            $rows[] = array_map(fn (string $key) => $day[$key] ?? null, array_keys(self::COLUMNS));
        }
        $totals = ['date' => 'Total periode'] + $this->card['totals'];
        $rows[] = array_map(fn (string $key) => $totals[$key] ?? null, array_keys(self::COLUMNS));

        return $rows;
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event): void {
            $sheet = $event->sheet->getDelegate();
            $end = 4 + count($this->card['rows']);
            $total = $end + 1;
            $sheet->freezePane('C5');
            $sheet->setAutoFilter("A4:S$end");
            $sheet->setShowGridlines(false);
            foreach ([1, 2, 3] as $line) {
                $sheet->mergeCells("A$line:S$line");
                $sheet->getRowDimension($line)->setRowHeight($line === 1 ? 28 : 20);
            }
            foreach (range('A', 'S') as $column) {
                $sheet->getColumnDimension($column)->setWidth(match ($column) {
                    'B' => 32,'K','F' => 21,default => 16
                });
            }
            for ($i = 5; $i <= $end; $i++) {
                $sheet->setCellValueExplicit('B'.$i, $this->product->nama_produk, DataType::TYPE_STRING);
                if ($i % 2 === 0) {
                    $sheet->getStyle("A$i:S$i")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F0F5F7');
                }
            }
            $sheet->getStyle("A5:A$end")->getNumberFormat()->setFormatCode('dd mmm yyyy');
            $sheet->getStyle("C5:S$total")->getNumberFormat()->setFormatCode('#,##0;[Red](#,##0);0');
            foreach (['F', 'K'] as $column) {
                $sheet->getStyle($column.'5:'.$column.$total)->getNumberFormat()->setFormatCode('"Rp" #,##0');
            }
            $sheet->getRowDimension(4)->setRowHeight(38);
            $sheet->getStyle('A4:S4')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
            foreach (['A1:S1' => '172C40', 'A4:F4' => '345269', 'G4:O4' => '08665B', 'P4:S4' => '81510C', "A$total:S$total" => '172C40'] as $range => $color) {
                $style = $sheet->getStyle($range);
                $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($color);
                $style->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
            }
            $sheet->getStyle('A1')->getFont()->setSize(14);
            $sheet->getStyle("O5:O$end")->getFont()->setBold(true)->getColor()->setRGB('08665B');
            $sheet->getStyle("R5:R$end")->getFont()->setBold(true)->getColor()->setRGB('81510C');
        }];
    }
}
