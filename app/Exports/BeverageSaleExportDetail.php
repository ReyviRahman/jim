<?php

namespace App\Exports;

use App\Actions\BeverageLocations;
use App\Actions\BeverageStockLedger;
use App\Models\Beverage;
use App\Models\BeverageRestock;
use App\Models\BeverageSale;
use Carbon\CarbonImmutable;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class BeverageSaleExportDetail implements FromQuery, ShouldAutoSize, WithEvents, WithHeadings, WithMapping, WithStyles
{
    use Exportable;

    public $searchProduct;

    public $start_date;

    public $end_date;

    private $rowNumber = 0;

    private $grandTotal = 0;

    private $totalItem = 0;

    public function __construct($searchProduct, $start_date, $end_date = null, private ?string $shift = null)
    {
        $this->searchProduct = $searchProduct;
        $this->start_date = $start_date;
        $this->end_date = $end_date;
    }

    public function query()
    {
        $query = BeverageSale::query()->with(['beverage' => function ($q) {
            $q->withTrashed();
        }]);

        if (! empty($this->searchProduct)) {
            $query->where(function ($q) {
                $q->whereHas('beverage', function ($q2) {
                    $q2->where('nama_produk', 'like', '%'.$this->searchProduct.'%');
                })
                    ->orWhere('nama_staff', 'like', '%'.$this->searchProduct.'%');
            });
        }

        if (! empty($this->start_date)) {
            if (! empty($this->end_date)) {
                $query->whereDate('waktu_transaksi', '>=', $this->start_date)
                    ->whereDate('waktu_transaksi', '<=', $this->end_date);
            } else {
                $query->whereDate('waktu_transaksi', $this->start_date);
            }
        }

        if (filled($this->shift)) {
            $query->where('shift', $this->shift);
        }

        return $query->latest();
    }

    public function headings(): array
    {
        return [
            'No',
            'Tanggal',
            'Staff',
            'Nama Pelanggan',
            'Produk',
            'Jumlah',
            'Harga Satuan',
            'Total',
            'Shift',
            'Metode Bayar',
        ];
    }

    public function map($sale): array
    {
        $this->grandTotal += $sale->productRevenue();
        $this->totalItem += $sale->isProductSale() ? $sale->jumlah_beli : 0;

        $metode = [
            'cash' => 'Cash',
            'deposit' => 'Deposit',
            'tf_bca_qris' => 'TF BCA/Qris',
            'operasional' => 'Operasional',
            'pengeluaran_umum' => 'Pengeluaran Umum',
            'deposit_hutang_cash' => 'Deposit/Cash',
            'deposit_hutang_qris' => 'Deposit/QRIS',
            'hutang' => 'Hutang',
        ];

        return [
            ++$this->rowNumber,
            $sale->waktu_transaksi->format('d M Y H:i'),
            $sale->nama_staff,
            $sale->nama_penghutang ?? '-',
            $sale->nama_produk ?? '-',
            $sale->jumlah_beli,
            $sale->harga_satuan,
            $sale->total_harga,
            ucfirst($sale->shift),
            $metode[$sale->keterangan_bayar] ?? $sale->keterangan_bayar,
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                // Insert title rows at top
                $sheet->insertNewRowBefore(1, 2);

                $startDateFormatted = $this->start_date ? date('d M Y', strtotime($this->start_date)) : '-';
                $endDateFormatted = $this->end_date ? date('d M Y', strtotime($this->end_date)) : null;

                $sheet->setCellValue('A1', 'LAPORAN PENJUALAN MINUMAN');
                $sheet->mergeCells('A1:J1');
                $sheet->getStyle('A1:J1')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 14, 'color' => ['argb' => 'FF000000']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);

                $periodeText = $endDateFormatted
                    ? 'Periode: '.$startDateFormatted.' s/d '.$endDateFormatted
                    : 'Periode: '.$startDateFormatted;
                $sheet->setCellValue('A2', $periodeText);
                $sheet->mergeCells('A2:J2');
                $sheet->getStyle('A2:J2')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11, 'color' => ['argb' => 'FF000000']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);

                // Style heading row (now at row 3)
                $sheet->getStyle('A3:J3')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['argb' => 'FF000000']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF22C55E']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
                ]);

                $lastRow = $sheet->getHighestRow() + 1;

                $sheet->setCellValue('A'.$lastRow, 'TOTAL PENJUALAN');
                $sheet->setCellValue('F'.$lastRow, $this->totalItem);
                $sheet->setCellValue('H'.$lastRow, $this->grandTotal);

                $sheet->getStyle('A'.$lastRow.':J'.$lastRow)->applyFromArray([
                    'font' => ['bold' => true],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF16A34A']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => Color::COLOR_BLACK]]],
                ]);

                $sheet->getStyle('F'.$lastRow)->applyFromArray([
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);

                $currencyFormat = '_("Rp"* #,##0_);_("Rp"* \(#,##0\);_("Rp"* "-"??_);_(@_)';
                $sheet->getStyle('H'.$lastRow)->getNumberFormat()->setFormatCode($currencyFormat);

                $sheet->getStyle('G4:G'.($lastRow - 1))->getNumberFormat()->setFormatCode($currencyFormat);
                $sheet->getStyle('H4:H'.($lastRow - 1))->getNumberFormat()->setFormatCode($currencyFormat);

                // === SECTION: STOCK DETAIL TABLE ===
                $stockHeaderRow = $lastRow + 2;
                $stockDataStartRow = $stockHeaderRow + 1;

                $beverages = Beverage::withTrashed()
                    ->when($this->searchProduct, fn ($q) => $q->where('nama_produk', 'like', '%'.$this->searchProduct.'%'))
                    ->orderBy('nama_produk')
                    ->get();

                $headers = ['Produk', 'Harga Modal', 'Harga Jual', 'Stok Awal', 'Ditambah', 'Jumlah Stok', 'Terjual', 'Jumlah Jual', 'Stok Akhir', 'Operasional', 'Adjustment', 'Gudang (fisik)', 'Kulkas (fisik)'];

                foreach ($headers as $index => $header) {
                    $col = $index + 1;
                    $colLetter = Coordinate::stringFromColumnIndex($col);
                    $sheet->setCellValue($colLetter.$stockHeaderRow, $header);
                }

                $currentRow = $stockDataStartRow;
                $end = $this->end_date ?: ($this->start_date ?: now('Asia/Jakarta')->toDateString());
                $start = $this->start_date ?: ($beverages->min('created_at')?->toDateString() ?? $end);
                $ledger = new BeverageStockLedger;
                $opening = $ledger->report($beverages, $start, $start)->current();
                $closing = $ledger->report($beverages, $end, $end)->current();
                $adjustments = (new BeverageLocations)->adjustments($beverages, $start, $end);
                $incoming = BeverageRestock::where('tipe', 'restock')->whereBetween('tanggal', [$start, $end])
                    ->groupBy('beverage_id')->selectRaw('beverage_id,SUM(jumlah_tambah) AS added')->pluck('added', 'beverage_id');
                $stockSales = BeverageSale::stockTotals($beverages->modelKeys(), $start, CarbonImmutable::parse($end)->addDay()->toDateString(), daily: false)->keyBy('beverage_id');
                foreach ($beverages as $beverage) {
                    $totals = $stockSales->get($beverage->id);
                    $terjual = (int) ($totals->sold ?? 0);
                    $operasional = (int) ($totals->operational ?? 0);
                    $ditambah = (int) $incoming->get($beverage->id, 0);
                    $adjustment = (int) $adjustments->get($beverage->id, 0);
                    $balance = $closing[$beverage->id];
                    $stokAkhir = $balance['close'] ?? $beverage->stok_sekarang;
                    $stokAwal = $opening[$beverage->id]['open'] ?? ($stokAkhir + $terjual + $operasional - $ditambah - $adjustment);
                    $jumlahStok = $stokAwal === null ? null : $stokAwal + $ditambah + $adjustment;
                    $jumlahJual = (int) ($totals->revenue ?? 0);

                    $sheet->setCellValue('A'.$currentRow, $beverage->nama_produk.($beverage->trashed() ? ' (Dihapus)' : ''));
                    $sheet->setCellValue('B'.$currentRow, $beverage->harga_modal);
                    $sheet->setCellValue('C'.$currentRow, $beverage->harga_jual);
                    $sheet->setCellValue('D'.$currentRow, $stokAwal);
                    $sheet->setCellValue('E'.$currentRow, $ditambah);
                    $sheet->setCellValue('F'.$currentRow, $jumlahStok);
                    $sheet->setCellValue('G'.$currentRow, $terjual);
                    $sheet->setCellValue('H'.$currentRow, $jumlahJual);
                    $sheet->setCellValue('I'.$currentRow, $stokAkhir);
                    $sheet->setCellValue('J'.$currentRow, $operasional);
                    $sheet->setCellValue('K'.$currentRow, $adjustment);
                    $sheet->setCellValue('L'.$currentRow, $balance['warehouse'] ?? '—');
                    $sheet->setCellValue('M'.$currentRow, $balance['fridge'] ?? '—');

                    $currentRow++;
                }

                $lastDataRow = $currentRow - 1;

                $sheet->getStyle("A{$stockHeaderRow}:M{$stockHeaderRow}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['argb' => 'FF000000']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF22C55E']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
                ]);

                if ($lastDataRow >= $stockDataStartRow) {
                    $sheet->getStyle("A{$stockDataStartRow}:M{$lastDataRow}")->applyFromArray([
                        'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
                        'font' => ['color' => ['argb' => 'FF000000']],
                    ]);

                    for ($row = $stockDataStartRow; $row <= $lastDataRow; $row++) {
                        if ($row % 2 === 0) {
                            $sheet->getStyle("A{$row}:J{$row}")->applyFromArray([
                                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF9FAFB']],
                            ]);
                        }
                    }
                }

                $currencyFormat = '_("Rp"* #,##0_);_("Rp"* \(#,##0\);_("Rp"* "-"??_);_(@_)';
                if ($lastDataRow >= $stockDataStartRow) {
                    $sheet->getStyle("B{$stockDataStartRow}:B{$lastDataRow}")->getNumberFormat()->setFormatCode($currencyFormat);
                    $sheet->getStyle("C{$stockDataStartRow}:C{$lastDataRow}")->getNumberFormat()->setFormatCode($currencyFormat);
                    $sheet->getStyle("H{$stockDataStartRow}:H{$lastDataRow}")->getNumberFormat()->setFormatCode($currencyFormat);
                }

                // === SECTION: SALES BY PAYMENT METHOD TABLES (VERTICAL) ===
                $nextTableRow = $lastDataRow + 3;

                $paymentMethodConfigs = [
                    'deposit' => ['label' => 'DEPOSIT', 'color' => 'FF0D9488'],
                    'cash' => ['label' => 'CASH', 'color' => 'FF22C55E'],
                    'tf_bca_qris' => ['label' => 'TF BCA/QRIS', 'color' => 'FF3B82F6'],
                    'operasional' => ['label' => 'OPERASIONAL', 'color' => 'FFF59E0B'],
                    'pengeluaran_umum' => ['label' => 'PENGELUARAN UMUM', 'color' => 'FFEF4444'],
                    'deposit_hutang_cash' => ['label' => 'DEPOSIT/CASH', 'color' => 'FFA855F7'],
                    'deposit_hutang_qris' => ['label' => 'DEPOSIT/QRIS', 'color' => 'FFEC4899'],
                    'hutang' => ['label' => 'HUTANG', 'color' => 'FF6366F1'],
                ];

                $methodHeaders = ['TANGGAL', 'STAFF', 'NAMA PELANGGAN', 'TOTAL'];
                $currencyFormat = '_("Rp"* #,##0_);_("Rp"* \(#,##0\);_("Rp"* "-"??_);_(@_)';

                $sheet->setCellValue('A'.$nextTableRow, 'PENJUALAN PER METODE PEMBAYARAN');
                $sheet->mergeCells('A'.$nextTableRow.':D'.$nextTableRow);
                $sheet->getStyle('A'.$nextTableRow.':D'.$nextTableRow)->applyFromArray([
                    'font' => ['bold' => true, 'size' => 14, 'color' => ['argb' => 'FF000000']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF16A34A']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);
                $nextTableRow++;

                foreach ($paymentMethodConfigs as $methodKey => $config) {
                    $salesByMethod = BeverageSale::query()
                        ->where('keterangan_bayar', $methodKey)
                        ->when($this->searchProduct, function ($query) {
                            $query->where(function ($q) {
                                $q->whereHas('beverage', function ($q2) {
                                    $q2->where('nama_produk', 'like', '%'.$this->searchProduct.'%');
                                })
                                    ->orWhere('nama_staff', 'like', '%'.$this->searchProduct.'%');
                            });
                        })
                        ->when($this->start_date, function ($query) {
                            if (! empty($this->end_date)) {
                                $query->whereDate('waktu_transaksi', '>=', $this->start_date)
                                    ->whereDate('waktu_transaksi', '<=', $this->end_date);
                            } else {
                                $query->whereDate('waktu_transaksi', $this->start_date);
                            }
                        })
                        ->orderBy('waktu_transaksi')
                        ->get();

                    // Label row
                    $sheet->setCellValue('A'.$nextTableRow, $config['label']);
                    $sheet->mergeCells('A'.$nextTableRow.':D'.$nextTableRow);
                    $sheet->getStyle('A'.$nextTableRow.':D'.$nextTableRow)->applyFromArray([
                        'font' => ['bold' => true, 'size' => 11, 'color' => ['argb' => 'FF000000']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $config['color']]],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    ]);
                    $nextTableRow++;

                    // Header row
                    $headerRow = $nextTableRow;
                    foreach ($methodHeaders as $index => $header) {
                        $colLetter = Coordinate::stringFromColumnIndex($index + 1);
                        $sheet->setCellValue($colLetter.$headerRow, $header);
                    }
                    $sheet->getStyle('A'.$headerRow.':D'.$headerRow)->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['argb' => 'FF000000']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $config['color']]],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                        'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
                    ]);
                    $nextTableRow++;

                    // Data rows
                    $dataStartRow = $nextTableRow;
                    $methodTotal = 0;
                    foreach ($salesByMethod as $sale) {
                        $sheet->setCellValue('A'.$nextTableRow, $sale->waktu_transaksi->format('d M Y H:i'));
                        $sheet->setCellValue('B'.$nextTableRow, $sale->nama_staff);
                        $sheet->setCellValue('C'.$nextTableRow, $sale->nama_penghutang ?? '-');
                        $sheet->setCellValue('D'.$nextTableRow, $sale->total_harga);
                        $methodTotal += $sale->total_harga;
                        $nextTableRow++;
                    }

                    $lastDataRowForMethod = $nextTableRow - 1;
                    if ($lastDataRowForMethod >= $dataStartRow) {
                        $sheet->getStyle("A{$dataStartRow}:D{$lastDataRowForMethod}")->applyFromArray([
                            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
                            'font' => ['color' => ['argb' => 'FF000000']],
                        ]);

                        for ($row = $dataStartRow; $row <= $lastDataRowForMethod; $row++) {
                            if ($row % 2 === 0) {
                                $sheet->getStyle("A{$row}:D{$row}")->applyFromArray([
                                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF9FAFB']],
                                ]);
                            }
                        }

                        $sheet->getStyle("D{$dataStartRow}:D{$lastDataRowForMethod}")->getNumberFormat()->setFormatCode($currencyFormat);
                    }

                    // Total row
                    $totalRow = $nextTableRow;
                    $sheet->setCellValue('A'.$totalRow, 'TOTAL '.$config['label']);
                    $sheet->mergeCells('A'.$totalRow.':C'.$totalRow);
                    $sheet->setCellValue('D'.$totalRow, $methodTotal);
                    $sheet->getStyle("A{$totalRow}:D{$totalRow}")->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['argb' => 'FF000000']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $config['color']]],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                        'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
                    ]);
                    $sheet->getStyle('D'.$totalRow)->getNumberFormat()->setFormatCode($currencyFormat);
                    $nextTableRow += 2;
                }
            },
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [];
    }
}
