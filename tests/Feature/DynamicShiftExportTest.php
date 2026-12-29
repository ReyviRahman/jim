<?php

namespace Tests\Feature;

use App\Exports\BeverageSaleExport;
use App\Exports\BeverageSaleExportDetail;
use App\Exports\BeverageStockCombinedSheet;
use App\Exports\PenjualanExport;
use App\Models\Beverage;
use App\Models\BeverageRestock;
use App\Models\BeverageSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use Maatwebsite\Excel\Sheet;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

class DynamicShiftExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_includes_arbitrary_shifts_and_combines_case_variants(): void
    {
        $this->createSale('pagi');
        $this->createSale('Middle');
        $this->createSale('middle');
        $sheet = $this->render(new BeverageSaleExport('', '2026-09-10'));

        $this->assertSame('SHIFT PAGI: Kasir', $sheet->getCell('A1')->getValue());
        $this->assertSame('SHIFT MIDDLE: Kasir', $sheet->getCell('C1')->getValue());
        $this->assertEquals(10000, $sheet->getCell('D3')->getValue());
        $this->assertEquals(15000, $sheet->getCell('D13')->getValue());
    }

    public function test_summary_supports_more_than_thirteen_shifts(): void
    {
        foreach (range(1, 14) as $index) {
            $this->createSale('Shift '.$index);
        }

        $sheet = $this->render(new BeverageSaleExport('', '2026-09-10'));

        $this->assertSame('SHIFT SHIFT 14: Kasir', $sheet->getCell('AA1')->getValue());
        $this->assertEquals(5000, $sheet->getCell('AB3')->getValue());
        $this->assertEquals(70000, $sheet->getCell('AB13')->getValue());
    }

    public function test_beverage_exports_apply_selected_shift(): void
    {
        $this->createSale('pagi');
        $middle = $this->createSale('Middle');
        $sheet = $this->render(new BeverageSaleExport('', '2026-09-10', null, 'middle'));

        $this->assertSame('SHIFT MIDDLE: Kasir', $sheet->getCell('A1')->getValue());
        $this->assertEquals(5000, $sheet->getCell('B13')->getValue());

        $detail = new BeverageSaleExportDetail('', '2026-09-10', null, 'middle');
        $this->assertSame([$middle->id], $detail->query()->pluck('id')->all());
    }

    public function test_combined_report_lists_every_shift_worked_by_staff(): void
    {
        $this->createSale('pagi');
        $this->createSale('Middle');
        $sheet = $this->render(new BeverageStockCombinedSheet('2026-09-10', '2026-09-10', null));

        $this->assertSame('KASIR (PAGI, MIDDLE)', $sheet->getCell('A3')->getValue());
        $this->assertEquals(10000, $sheet->getCell('B5')->getValue());
    }

    public function test_membership_heading_distinguishes_all_shifts_from_a_shift_named_all(): void
    {
        $all = $this->render(new PenjualanExport(collect(), [], '2026-09-10', '2026-09-10', ''));
        $named = $this->render(new PenjualanExport(collect(), [], '2026-09-10', '2026-09-10', 'all'));

        $this->assertStringContainsString('SEMUA SHIFT', $all->getCell('A1')->getValue());
        $this->assertStringContainsString('ADMIN ALL -', $named->getCell('A1')->getValue());
    }

    public function test_detail_stock_accounts_for_operational_use_without_inflating_sales(): void
    {
        $beverage = Beverage::factory()->create(['nama_produk' => 'Crystalin 600 ml', 'stok_sekarang' => 16, 'harga_jual' => 5000]);
        BeverageRestock::create(['beverage_id' => $beverage->id, 'tanggal' => '2026-09-01', 'jumlah_tambah' => 886, 'tipe' => 'restock']);

        foreach (['cash' => 854, 'operasional' => 25, 'deposit_hutang_cash' => 46, 'deposit_hutang_qris' => 3, 'pengeluaran_umum' => 2] as $method => $quantity) {
            BeverageSale::create([
                'beverage_id' => $beverage->id,
                'nama_produk' => $beverage->nama_produk,
                'nama_staff' => 'Kasir',
                'waktu_transaksi' => '2026-09-01 12:00:00',
                'shift' => 'pagi',
                'jumlah_beli' => $quantity,
                'harga_satuan' => 5000,
                'total_harga' => $quantity * 5000,
                'keterangan_bayar' => $method,
            ]);
        }

        foreach (['2026-08-31', '2026-10-01'] as $date) {
            BeverageSale::create([
                'beverage_id' => $beverage->id,
                'nama_produk' => $beverage->nama_produk,
                'nama_staff' => 'Kasir',
                'waktu_transaksi' => $date.' 12:00:00',
                'shift' => 'pagi',
                'jumlah_beli' => 10,
                'harga_satuan' => 5000,
                'total_harga' => 50000,
                'keterangan_bayar' => 'operasional',
            ]);
        }

        $beverage->update(['harga_jual' => 6000]);
        $summary = $this->render(new BeverageSaleExport('', '2026-09-01'));
        $this->assertEquals(4270000, $summary->getCell('B13')->getValue());
        $this->assertEquals(4490000, $summary->getCell('B10')->getValue());

        foreach (['2026-09-30', null] as $endDate) {
            $sheet = $this->render(new BeverageSaleExportDetail('', '2026-09-01', $endDate));
            foreach ($sheet->toArray(null, true, false) as $row) {
                if ($row[0] === 'Crystalin 600 ml') {
                    $this->assertEquals(9, $row[3]);
                    $this->assertEquals(886, $row[4]);
                    $this->assertEquals(895, $row[5]);
                    $this->assertEquals(854, $row[6]);
                    $this->assertEquals(4270000, $row[7]);
                    $this->assertEquals(16, $row[8]);
                    $this->assertEquals(25, $row[9]);

                    continue 2;
                }
            }
            $this->fail('Stock detail row was not exported.');
        }
    }

    public function test_deposit_only_shift_is_visible_and_does_not_increase_cash(): void
    {
        $this->createSale('pagi')->update(['keterangan_bayar' => 'deposit', 'deposit_amount' => 5000]);
        $sheet = $this->render(new BeverageSaleExport('', '2026-09-10'));
        $this->assertSame('Deposit', $sheet->getCell('A10')->getValue());
        $this->assertEquals(5000, $sheet->getCell('B10')->getValue());
        $this->assertEquals(0, $sheet->getCell('B11')->getValue());
        $this->assertEquals(5000, $sheet->getCell('B14')->getValue());
    }

    public function test_stock_export_cash_total_includes_repayments_and_change_less_expenses(): void
    {
        $this->createSale('pagi')->update(['save_deposit' => 10000]);
        $this->createSale('pagi')->update(['keterangan_bayar' => 'deposit_hutang_cash', 'total_harga' => 10000]);
        $this->createSale('pagi')->update(['keterangan_bayar' => 'pengeluaran_umum', 'total_harga' => 2000]);
        $sheet = $this->render(new BeverageStockCombinedSheet('2026-09-10', '2026-09-10', null));
        foreach ($sheet->toArray(null, true, false) as $row) {
            $index = array_search('GRAND TOTAL (UANG REAL)', $row, true);
            if ($index !== false) {
                $this->assertEquals(23000, $row[$index + 1]);

                return;
            }
        }
        $this->fail('Grand total kas tidak ditemukan.');
    }

    private function render(WithEvents $export): Worksheet
    {
        $sheet = (new Spreadsheet)->getActiveSheet();
        $export->registerEvents()[AfterSheet::class](new AfterSheet(new Sheet($sheet), $export));

        return $sheet;
    }

    private function createSale(string $shift): BeverageSale
    {
        $beverage = Beverage::factory()->create();

        return BeverageSale::create([
            'beverage_id' => $beverage->id,
            'nama_produk' => $beverage->nama_produk,
            'nama_staff' => 'Kasir',
            'waktu_transaksi' => '2026-09-10 12:00:00',
            'shift' => $shift,
            'jumlah_beli' => 1,
            'harga_satuan' => 5000,
            'total_harga' => 5000,
            'keterangan_bayar' => 'cash',
        ]);
    }
}
