<?php

use App\Http\Controllers\Admin\BonusPaymentPdfController;
use App\Http\Controllers\Admin\MembershipInvoiceController;
use App\Http\Controllers\Admin\MembershipTransactionInvoiceController;
use App\Http\Controllers\Admin\SesiPtSlipController;
use App\Http\Controllers\BeverageApiController;
use App\Http\Controllers\BeverageInvoiceImageController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\MembershipInvoiceVerificationController;
use App\Http\Controllers\MembershipTransactionInvoiceVerificationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::post('/impersonation/{user}/start', [ImpersonationController::class, 'start'])
        ->middleware('throttle:10,1')->name('impersonation.start');
    Route::post('/impersonation/stop', [ImpersonationController::class, 'stop'])
        ->name('impersonation.stop');
});

Route::get('/', fn () => redirect()->route(request()->user()?->dashboardRoute() ?? 'login'))
    ->name('home');

// --- HALAMAN PUBLIK (Bisa diakses siapa saja) ---
Route::livewire('/device-events', 'pages::device-events')
    ->name('device-events.index');

Route::get('/invoice/membership/{membership}/verify', MembershipInvoiceVerificationController::class)
    ->middleware(['signed', 'throttle:60,1'])
    ->name('membership.invoice.verify');

Route::get('/invoice/transaction/{membershipTransaction}/verify', MembershipTransactionInvoiceVerificationController::class)
    ->middleware(['signed', 'throttle:60,1'])
    ->name('transaction.invoice.verify');

// --- API ROUTES ---
Route::middleware('auth')->group(function () {
    Route::get('/api/beverages/search', [BeverageApiController::class, 'search']);
    Route::get('/api/beverages/deposits', [BeverageApiController::class, 'activeDeposits']);
    Route::post('/admin/beverages/pos/process', [BeverageApiController::class, 'processSale'])->name('admin.beverages.pos.process');
});

// --- HALAMAN GUEST (Hanya bisa diakses jika BELUM login) ---
Route::middleware('guest')->group(function () {

    Route::livewire('/login', 'pages::login')
        ->name('login');

    // Pendaftaran biasanya untuk orang yang belum punya akun
    Route::livewire('/pendaftaran/member', 'pages::registration.registration')
        ->name('member.register');
});

// --- HALAMAN YANG BUTUH LOGIN (AUTH) ---
Route::middleware('auth')->group(function () {

    // GROUP 1: KHUSUS MEMBER
    // Middleware: harus login DAN role = member
    Route::middleware('role:member')->prefix('dashboard/member')->group(function () {

        Route::livewire('/home', 'pages::dashboard.member.home')
            ->name('member.dashboard');

        Route::livewire('/absensi', 'pages::dashboard.member.absensi')
            ->name('member.absensi');

        Route::livewire('/riwayat-kehadiran', 'pages::dashboard.member.kehadiran')
            ->name('member.kehadiran.index');

        Route::livewire('/jadwal-pt', 'pages::dashboard.member.jadwal-pt.index')
            ->name('member.jadwal-pt.index');

        // Route::livewire('/paket', 'pages::dashboard.member.package')
        //     ->name('member.paket.index');

        Route::livewire('/paket/{package}/checkout', 'pages::dashboard.member.package.checkout')
            ->name('member.paket.checkout');
    });

    Route::middleware('role:pt')->prefix('dashboard/pt')->group(function () {
        Route::livewire('/total-sesi', 'pages::dashboard.pt.total-sesi')
            ->name('pt.total-sesi.index');

        Route::livewire('/absensi', 'pages::dashboard.pt.absensi')
            ->name('pt.absensi');

        Route::livewire('/riwayat-kehadiran', 'pages::dashboard.pt.kehadiran')
            ->name('pt.kehadiran.index');

        Route::livewire('/booking-jadwal', 'pages::dashboard.pt.booking-jadwal.index')
            ->name('pt.booking-jadwal.index');
    });

    // GROUP 2: KHUSUS ADMIN
    // Middleware: harus login DAN role = admin
    Route::middleware('role:admin,kasir_gym,manager_offline,head_coach')->prefix('dashboard/admin')->group(function () {
        Route::livewire('/', 'pages::dashboard.admin.index')
            ->middleware('can:access-gym-management-pages')
            ->name('admin.dashboard');

        Route::livewire('/absensi', 'pages::dashboard.admin.absensi')
            ->name('admin.absensi.index');

        Route::livewire('/absensi-karyawan', 'pages::dashboard.admin.absensi')
            ->middleware('can:view-employee-attendance')
            ->defaults('employeesOnly', true)
            ->name('admin.absensi-karyawan.index');

        Route::livewire('/penjualan', 'pages::dashboard.admin.penjualan.index')
            ->middleware('can:access-gym-management-pages')
            ->name('admin.penjualan.index');
        Route::livewire('/operasional-pengeluaran', 'pages::dashboard.admin.operasional-pengeluaran.index')
            ->middleware('role:admin,kasir_gym,manager_offline')
            ->name('admin.operasional-pengeluaran.index');
        Route::get('/penjualan/{membershipTransaction}/invoice', [MembershipTransactionInvoiceController::class, 'download'])
            ->name('admin.penjualan.invoice');
        Route::livewire('/pengeluaran', 'pages::dashboard.admin.pengeluaran.index')->name('admin.pengeluaran.index');
        Route::livewire('/pengeluaran/create', 'pages::dashboard.admin.pengeluaran.create')->name('admin.pengeluaran.create');

        // --- Membership Management ---
        Route::livewire('/membership', 'pages::dashboard.admin.membership')
            ->name('admin.membership.index');

        Route::livewire('/pt-berjalan', 'pages::dashboard.admin.pt-berjalan')
            ->middleware('can:access-gym-management-pages')
            ->name('admin.pt-berjalan.index');

        Route::livewire('/pt-berjalan/coach/{coach}', 'pages::dashboard.admin.pt-berjalan.coach')
            ->whereNumber('coach')
            ->middleware('can:access-gym-management-pages')
            ->name('admin.pt-berjalan.coach');

        Route::livewire('/pt-berjalan/belum-ada-coach', 'pages::dashboard.admin.pt-berjalan.coach')
            ->middleware('can:access-gym-management-pages')
            ->name('admin.pt-berjalan.unassigned');

        Route::livewire('/pt-expired', 'pages::dashboard.admin.pt-berjalan')
            ->defaults('expired', true)->name('admin.pt-expired.index');

        Route::livewire('/pt-expired/coach/{coach}', 'pages::dashboard.admin.pt-berjalan.coach')
            ->defaults('expired', true)->whereNumber('coach')->name('admin.pt-expired.coach');

        Route::livewire('/pt-expired/belum-ada-coach', 'pages::dashboard.admin.pt-berjalan.coach')
            ->defaults('coach', null)->defaults('expired', true)->name('admin.pt-expired.unassigned');

        Route::livewire('/riwayat', 'pages::dashboard.admin.riwayat.index')
            ->name('admin.riwayat.index');

        Route::get('/riwayat/membership/{membership}/invoice', [MembershipInvoiceController::class, 'download'])
            ->name('admin.riwayat.membership.invoice');

        Route::livewire('/riwayat/{user}', 'pages::dashboard.admin.riwayat.detail')
            ->name('admin.riwayat.detail');

        Route::livewire('/membership/gabung', 'pages::dashboard.admin.membership.gabung')
            ->name('admin.membership.gabung');

        Route::livewire('/membership/gabung/daftar-member', 'pages::dashboard.admin.membership.daftar-member')
            ->name('admin.membership.gabung.daftar-member');

        Route::livewire('/membership/paket', 'pages::dashboard.admin.membership.paket')
            ->name('admin.membership.paket');

        Route::livewire('/membership/{membership}/hold', 'pages::dashboard.admin.membership.hold')
            ->middleware('role:admin')
            ->name('admin.membership.hold');

        Route::livewire('/akun/member', 'pages::dashboard.admin.akun.member.index')
            ->middleware('can:access-gym-management-pages')
            ->name('admin.akun.member.index');

        Route::livewire('/akun/member/create', 'pages::dashboard.admin.akun.member.create')
            ->name('admin.akun.member.create');

        Route::livewire('/akun/member/{user}/edit', 'pages::dashboard.admin.akun.member.edit')
            ->name('admin.akun.member.edit');

        // Route::livewire('/akun/{user}', 'pages::dashboard.admin.akun.detail')
        //     ->name('admin.akun.detail');

        Route::livewire('/membership/cicilan', 'pages::dashboard.admin.cicilan.index')->name('admin.cicilan.index');
        Route::livewire('/pt-cicilan', 'pages::dashboard.admin.cicilan.index')->defaults('ptOnly', true)->name('admin.pt-cicilan.index');
        Route::livewire('/membership/cicilan/{membership}/pay', 'pages::dashboard.admin.cicilan.pay')->name('admin.cicilan.pay');

        Route::livewire('/membership/non-member', 'pages::dashboard.admin.membership.non-member')
            ->name('admin.membership.non-member');

        Route::livewire('/membership/renew/{id}', 'pages::dashboard.admin.renew.create')->name('admin.membership.renew');

        Route::livewire('/jadwal-pt', 'pages::dashboard.admin.jadwal-pt.index')
            ->name('admin.jadwalpt.index');

        Route::livewire('/pt-booking', 'pages::dashboard.admin.pt-booking.index')
            ->name('admin.pt-booking.index');

        Route::livewire('/rekap-bonus', 'pages::dashboard.admin.rekap-bonus.index')
            ->name('admin.rekap-bonus.index');

        Route::livewire('/rekap-bonus/{user}/detail', 'pages::dashboard.admin.rekap-bonus.detail')
            ->name('admin.rekap-bonus.detail');

        Route::get('/rekap-bonus/{user}/payments/{paymentId}/pdf', BonusPaymentPdfController::class)
            ->whereNumber('paymentId')
            ->name('admin.rekap-bonus.payment.pdf');

        Route::livewire('/booking-jadwal', 'pages::dashboard.admin.booking-jadwal.index')
            ->name('admin.booking-jadwal.index');

    });

    Route::livewire('/dashboard/admin/membership/{id}/edit', 'pages::dashboard.admin.membership.edit')
        ->middleware('role:admin,head_coach,manager_offline')
        ->name('admin.membership.edit');

    Route::middleware('role:admin,head_coach')->prefix('dashboard/admin')->group(function () {

        Route::livewire('/pengeluaran/{expense}/edit', 'pages::dashboard.admin.pengeluaran.edit')->name('admin.pengeluaran.edit');

        Route::livewire('/akun/admin', 'pages::dashboard.admin.akun.admin.index')
            ->name('admin.akun.admin.index');

        Route::livewire('/akun/admin/create', 'pages::dashboard.admin.akun.admin.create')
            ->name('admin.akun.admin.create');

        Route::livewire('/akun/admin/{user}/edit', 'pages::dashboard.admin.akun.admin.edit')
            ->name('admin.akun.admin.edit');

        Route::livewire('/akun/trainer', 'pages::dashboard.admin.akun.trainer.index')
            ->name('admin.akun.trainer.index');

        Route::livewire('/akun/trainer/create', 'pages::dashboard.admin.akun.trainer.create')
            ->name('admin.akun.trainer.create');

        Route::livewire('/akun/trainer/{user}/edit', 'pages::dashboard.admin.akun.trainer.edit')
            ->name('admin.akun.trainer.edit');

        Route::livewire('/foto-coach', 'pages::dashboard.admin.foto-coach.index')
            ->name('admin.foto-coach.index');

        Route::livewire('/akun/sales', 'pages::dashboard.admin.akun.sales.index')
            ->name('admin.akun.sales.index');

        Route::livewire('/akun/sales/create', 'pages::dashboard.admin.akun.sales.create')
            ->name('admin.akun.sales.create');

        Route::livewire('/akun/sales/{user}/edit', 'pages::dashboard.admin.akun.sales.edit')
            ->name('admin.akun.sales.edit');

        // --- Package Management ---
        // Saya kelompokkan lagi dengan prefix 'package' biar URL rapi
        Route::prefix('package')->group(function () {

            Route::livewire('/', 'pages::dashboard.admin.package')
                ->name('admin.packages.index'); // List Data

            Route::livewire('/create', 'pages::dashboard.admin.package.create')
                ->name('admin.packages.create'); // Form Input

            Route::livewire('/{package}/edit', 'pages::dashboard.admin.package.edit')
                ->name('admin.packages.edit'); // Edit
        });

        Route::livewire('/sesi-pt', 'pages::dashboard.admin.sesi-pt.index')
            ->name('admin.sesi-pt.index');

        Route::livewire('/sesi-pt/{user}/detail', 'pages::dashboard.admin.sesi-pt.detail')
            ->name('admin.sesi-pt.detail');

        Route::livewire('/sesi-pt/membership/{membership}/detail', 'pages::dashboard.admin.sesi-pt.membership-detail')
            ->name('admin.sesi-pt.membership-detail');

        Route::get('/sesi-pt/payment-batch/{batch}/print', [SesiPtSlipController::class, 'printPaymentBatch'])
            ->name('admin.sesi-pt.payment-batch-print');

        Route::get('/sesi-pt/membership/{membership}/attendance-pdf', [SesiPtSlipController::class, 'printAttendance'])
            ->name('admin.sesi-pt.attendance-pdf');
    });

    Route::middleware('role:admin,kasir_gym,manager_offline,kasir_minum')->prefix('dashboard/admin')->group(function () {
        Route::livewire('/beverages', 'pages::dashboard.admin.beverages.index')
            ->name('admin.beverages.index');

        Route::livewire('/beverages/kartu-harian', 'pages::dashboard.admin.beverages.daily-card')
            ->name('admin.beverages.daily-card');

        Route::livewire('/beverages/create', 'pages::dashboard.admin.beverages.create')
            ->name('admin.beverages.create');

        Route::livewire('/beverages/{beverage}/edit', 'pages::dashboard.admin.beverages.edit')
            ->name('admin.beverages.edit');

        Route::livewire('/beverages/restock', 'pages::dashboard.admin.beverages.restock')
            ->name('admin.beverages.restock');

        Route::livewire('/beverages/pos', 'pages::dashboard.admin.beverages.pos')
            ->name('admin.beverages.pos');

        Route::livewire('/beverages/sales', 'pages::dashboard.admin.beverages.sales')
            ->name('admin.beverages.sales');

        Route::livewire('/beverages/hutang', 'pages::dashboard.admin.beverages.hutang')
            ->name('admin.beverages.hutang');

        Route::livewire('/beverages/deposit', 'pages::dashboard.admin.beverages.deposit')
            ->name('admin.beverages.deposit');

        Route::livewire('/beverages/invoice', 'pages::dashboard.admin.beverages.invoice')
            ->name('admin.beverages.invoice');

        Route::livewire('/beverages/invoice/create', 'pages::dashboard.admin.beverages.invoice-create')
            ->name('admin.beverages.invoice.create');

        Route::get('/beverages/invoice/{invoice}/image', BeverageInvoiceImageController::class)->name('admin.beverages.invoice.image');

        Route::livewire('/beverages/invoice/{invoice}/edit', 'pages::dashboard.admin.beverages.invoice-edit')
            ->name('admin.beverages.invoice.edit');
    });

    Route::middleware('role:admin')->prefix('dashboard/admin')->group(function () {
        Route::livewire('/shift-absen', 'pages::dashboard.admin.shift-absen.index')
            ->name('admin.shift-absen.index');

        Route::livewire('/rentang-bonus', 'pages::dashboard.admin.rentang-bonus')
            ->name('admin.rentang-bonus.index');

        Route::livewire('/pengaturan/whatsapp', 'pages::dashboard.admin.pengaturan.whatsapp')
            ->name('admin.whatsapp.settings');
    });
});
