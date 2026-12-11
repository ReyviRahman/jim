<?php
use Livewire\Attributes\Title;
use Livewire\Attributes\Layout;
use Livewire\Component;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\WithPagination;
use App\Models\GymPackage;

new #[Layout('layouts::empty')] #[Title('FRANS GYM | Pusat Kebugaran Terbaik di Jambi')] class extends Component 
{
    use WithPagination;

    public function logout()
    {
        Auth::logout();
        session()->invalidate();
        session()->regenerateToken();

        return $this->redirect('/', navigate: true);
    }
    
    public function with(): array
    {
        return [
            // 3. Ubah nama dari 'trainerPages' menjadi 'trainers'
            // 4. Ganti ->get() menjadi ->paginate(6) (misal: tampilkan 6 PT per halaman)
            'trainers' => User::where('role', 'pt')
                              ->where('is_active', true)
                              ->whereNotIn('name', ['Wira Harianto', 'Melvin'])
                              ->paginate(3),
            'packagesByType' => GymPackage::query()
                ->where('is_active', true)
                ->orderBy('id')
                ->get(['id', 'type', 'name', 'category', 'max_members', 'pt_sessions'])
                ->groupBy('type'),
        ];
    }
};
?>

<div class="bg-neutral-primary-soft min-h-screen">
    <nav x-data="{
            activeSection: 'beranda',
            initObserver() {
                const observer = new IntersectionObserver((entries) => {
                    entries.forEach(entry => {
                        if (entry.isIntersecting) {
                            this.activeSection = entry.target.id;
                        }
                    });
                }, { rootMargin: '-40% 0px -60% 0px' }); // Mendeteksi saat bagian tersebut menyentuh tengah layar
                
                // Pantau semua elemen yang punya ID
                document.querySelectorAll('div[id], footer[id]').forEach((el) => {
                    observer.observe(el);
                });
            }
        }"
        x-init="initObserver()"
        class="bg-black fixed w-full z-20 top-0 start-0 border-b border-gray-800 transition-all duration-300">
        
        <div class="max-w-7xl w-full flex flex-wrap items-center mx-auto p-4">
            
            <a href="/" class="flex items-center space-x-3 rtl:space-x-reverse">
                <img src="{{ asset('icon.png') }}" class="h-7" alt="FRANS GYM Logo" />
                <span class="self-center text-xl text-brand font-semibold whitespace-nowrap">FRANS GYM</span>
            </a>
            
            <div class="flex items-center md:order-2 space-x-3 md:space-x-0 rtl:space-x-reverse ms-auto md:ms-6">
                @auth
                    <button type="button" class="flex text-sm bg-black rounded-full md:me-3 focus:ring-4 focus:ring-brand" id="user-menu-button" aria-expanded="false" data-dropdown-toggle="user-dropdown" data-dropdown-placement="bottom">
                        <span class="sr-only">Open user menu</span>
                        <img class="w-8 h-8 rounded-full object-cover" src="{{ asset('storage/' . Auth::user()->photo) }}" alt="{{ Auth::user()->name }}">
                    </button>
                    
                    <div class="z-50 hidden bg-black border border-default-medium rounded-base shadow-lg w-44" id="user-dropdown">
                        <div class="px-4 py-3 text-sm border-b border-default">
                            <span class="block text-brand font-medium">{{ Auth::user()->name }}</span>
                            <span class="block text-white truncate">{{ Auth::user()->email }}</span>
                        </div>
                        <ul class="p-2 text-sm text-white font-medium" aria-labelledby="user-menu-button">
                            <li>
                                <a href="{{ Auth::user()->isHeadCoach() ? route('admin.cicilan.index') : match(Auth::user()->role) { 'admin' => route('admin.absensi.index'), 'pt' => route('pt.absensi'), 'kasir_gym', 'manager_offline' => route('admin.absensi.index'), 'kasir_minum' => route('admin.beverages.index'), default => route('member.dashboard') } }}" class="inline-flex items-center w-full p-2 hover:bg-neutral-tertiary-medium hover:text-brand rounded transition-colors">Dashboard</a>
                            </li>
                            <li>
                                <a href="#" class="inline-flex items-center w-full p-2 hover:bg-neutral-tertiary-medium hover:text-brand rounded transition-colors">Settings</a>
                            </li>
                            <li>
                                <button type="button" wire:click="logout" wire:loading.attr="disabled" wire:target="logout" class="inline-flex items-center w-full p-2 hover:bg-neutral-tertiary-medium hover:text-brand rounded disabled:opacity-50 disabled:cursor-not-allowed transition-colors">
                                    <span wire:loading.remove wire:target="logout">Sign out</span>
                                    <span wire:loading wire:target="logout" class="flex items-center">
                                        <svg class="animate-spin -ml-1 mr-2 h-4 w-4 text-current" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg> Signing out...
                                    </span>
                                </button>
                            </li>
                        </ul>
                    </div>
                @endauth

                <button data-collapse-toggle="navbar-user" type="button" class="inline-flex items-center p-2 w-10 h-10 justify-center text-sm text-brand rounded-base md:hidden hover:bg-gray-800 hover:text-brand focus:outline-none focus:ring-2 focus:ring-brand" aria-controls="navbar-user" aria-expanded="false">
                    <span class="sr-only">Open main menu</span>
                    <svg class="w-6 h-6" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24"><path stroke="currentColor" stroke-linecap="round" stroke-width="2" d="M5 7h14M5 12h14M5 17h14" /></svg>
                </button>
            </div>
            
            <div class="items-center justify-between hidden w-full md:flex md:w-auto md:order-1 md:ms-auto" id="navbar-user">
                <ul class="font-medium flex flex-col p-4 md:p-0 mt-4 border border-gray-800 rounded-base bg-black md:flex-row md:space-x-8 rtl:space-x-reverse md:mt-0 md:border-0">
                    <li>
                        <a href="#beranda"
                            :class="activeSection === 'beranda' ? 'text-brand md:text-brand font-bold' : 'text-white'"
                            class="block py-2 px-3 rounded md:p-0 hover:bg-gray-800 md:hover:bg-transparent md:hover:text-brand transition-colors">
                            Beranda
                        </a>
                    </li>
                    <li>
                        <a href="#tentang"
                            :class="activeSection === 'tentang' ? 'text-brand md:text-brand font-bold' : 'text-white'"
                            class="block py-2 px-3 rounded md:p-0 hover:bg-gray-800 md:hover:bg-transparent md:hover:text-brand transition-colors">
                            Tentang Kami
                        </a>
                    </li>
                    <li>
                        <a href="#fasilitas"
                            :class="activeSection === 'fasilitas' ? 'text-brand md:text-brand font-bold' : 'text-white'"
                            class="block py-2 px-3 rounded md:p-0 hover:bg-gray-800 md:hover:bg-transparent md:hover:text-brand transition-colors">
                            Fasilitas
                        </a>
                    </li>
                    <li>
                        <a href="#paket"
                            :class="activeSection === 'paket' ? 'text-brand md:text-brand font-bold' : 'text-white'"
                            class="block py-2 px-3 rounded md:p-0 hover:bg-gray-800 md:hover:bg-transparent md:hover:text-brand transition-colors">
                            Paket
                        </a>
                    </li>
                    <li>
                        <a href="#pelatih"
                            :class="activeSection === 'pelatih' ? 'text-brand md:text-brand font-bold' : 'text-white'"
                            class="block py-2 px-3 rounded md:p-0 hover:bg-gray-800 md:hover:bg-transparent md:hover:text-brand transition-colors">
                            Tim Pelatih
                        </a>
                    </li>
                    <li>
                        <a href="#pencapaian"
                            :class="activeSection === 'pencapaian' ? 'text-brand md:text-brand font-bold' : 'text-white'"
                            class="block py-2 px-3 rounded md:p-0 hover:bg-gray-800 md:hover:bg-transparent md:hover:text-brand transition-colors">
                            Pencapaian
                        </a>
                    </li>
                    
                    @guest
                        <li>
                            <a href="/pendaftaran/member" wire:navigate
                                class="block py-2 px-3 rounded md:p-0 md:border-0 text-white md:hover:text-brand hover:bg-gray-800 md:hover:bg-transparent transition-colors">
                                Daftar
                            </a>
                        </li>
                        <li>
                            <a href="{{ route('login') }}" wire:navigate
                                class="block py-2 px-3 rounded md:p-0 md:border-0 text-white hover:bg-gray-800 md:hover:bg-transparent md:hover:text-brand transition-colors">
                                Login
                            </a>
                        </li>
                    @endguest
                </ul>
            </div>
            
        </div>
    </nav>
    
    <div id="beranda" class="relative min-h-[600px] flex items-center pt-16">
        <div class="absolute inset-0 overflow-hidden">
            <img class="w-full h-full object-cover object-[center_70%]" 
                 src="{{ asset('bg-home.png') }}" 
                 alt="Suasana Frans Gym">
            <div class="absolute inset-0 bg-neutral-900/60 mix-blend-multiply"></div>
        </div>
        
        <div class="relative max-w-7xl mx-auto py-24 px-4 sm:py-32 sm:px-6 lg:px-8 flex flex-col items-start text-left">
            <h1 class="text-4xl font-extrabold tracking-tight text-white sm:text-5xl lg:text-6xl md:w-3/4 lg:w-2/3">
                Bentuk Tubuh Idealmu Bersama <span class="text-brand">FRANS GYM</span>
            </h1>
            <p class="mt-6 max-w-2xl text-xl text-gray-300">
                Pusat kebugaran terlengkap di Jambi dengan peralatan modern, lingkungan yang suportif, dan Personal Trainer profesional yang siap membantu mencapai target fitnesmu.
            </p>
            <div class="mt-10 flex flex-col sm:flex-row gap-4 justify-start">
                <a href="/pendaftaran/member" wire:navigate class="inline-flex items-center justify-center px-8 py-3 border border-transparent text-base font-medium rounded-md text-black bg-brand hover:bg-brand-strong transition-colors shadow-lg w-full sm:w-auto">
                    Daftar Member Sekarang
                </a>
            </div>
        </div>
    </div>

    <div id="tentang" class="py-16 sm:py-24 bg-white scroll-mt-16">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="lg:grid lg:grid-cols-2 lg:gap-16 items-center">
                
                <div class="mb-10 lg:mb-0 relative">
                    <div class="relative rounded-2xl overflow-hidden shadow-xl aspect-w-4 aspect-h-3 sm:aspect-w-16 sm:aspect-h-9 lg:aspect-none lg:h-full">
                        <img class="w-full h-full  rounded-2xl lg:h-[500px]" 
                            src="{{ asset('parkiran.jpg') }}" 
                            alt="Fasilitas dan Komunitas Frans Gym">
                    </div>
                    <div class="hidden lg:block absolute -bottom-6 -right-6 w-32 h-32 bg-brand rounded-full opacity-20 -z-10"></div>
                    <div class="hidden lg:block absolute -top-6 -left-6 w-24 h-24 bg-brand-strong rounded-xl opacity-20 -z-10"></div>
                </div>
                
                <div class="flex flex-col justify-center">
                    <h2 class="text-base font-semibold text-brand tracking-wide uppercase">Tentang Kami</h2>
                    <p class="mt-2 text-3xl leading-8 font-extrabold tracking-tight text-gray-900 sm:text-4xl">
                        Membangun Gaya Hidup Sehat & Aktif
                    </p>
                    <div class="mt-6 text-lg text-gray-600 space-y-6 leading-relaxed">
                        <p>
                            <strong>Frans Gym</strong> adalah pusat kebugaran di Jambi yang siap membantu kamu mencapai kesehatan dan kebugaran optimal. Dengan fasilitas lengkap, suasana nyaman, dan program latihan untuk semua tingkat, hadir untuk mendukung perjalanan kebugaran kamu.
                        </p>
                        <p>
                            Tim pelatih profesional kami siap membimbing kamu dengan metode latihan yang efektif dan aman, sesuai dengan kebutuhan dan tujuan kamu. Di Frans Gym, kami tidak hanya menyediakan ruang untuk berolahraga, tetapi juga membangun komunitas yang mendukung gaya hidup sehat dan aktif.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div id="fasilitas" class="pb-16 sm:pb-24 bg-white scroll-mt-16">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="text-center max-w-3xl mx-auto mb-12">
                <h2 class="text-base font-semibold text-brand tracking-wide uppercase">Fasilitas Kami</h2>
                <p class="mt-2 text-3xl leading-8 font-extrabold tracking-tight text-gray-900 sm:text-4xl">
                    Fasilitas FRANS GYM Fitness
                </p>
                <p class="mt-4 text-lg text-gray-600">
                    Kami menyediakan lingkungan latihan terbaik dengan peralatan modern dan fasilitas yang menjamin kenyamanan Anda.
                </p>
            </div>

            <div class="flex flex-wrap justify-center gap-8 [&>div]:w-full md:[&>div]:w-[calc(50%_-_1rem)] lg:[&>div]:w-[calc(33.333%_-_1.34rem)]">
                
                <div class="bg-secondary p-6 rounded-2xl shadow-sm border border-gray-100 hover:shadow-md transition-shadow">
                    <div class="flex items-center mb-6">
                        <div class="w-12 h-12 bg-neutral-secondary-soft text-brand rounded-xl flex items-center justify-center mr-4 flex-shrink-0">
                            <svg class="w-6 h-6" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M18 3v5M6 3v5m14.5-4v1.5m0 0V7m0-1.5H22M3.5 4v1.5m0 0V7m0-1.5H2m16 0H6M7.277 19h9.447c1.237 0 1.856 0 2.112-.303c.58-.686-.532-1.594-.938-2.051c-.457-.516-.792-.646-1.468-.646H7.57c-.676 0-1.01.13-1.468.646c-.406.457-1.518 1.365-.938 2.051C5.42 19 6.04 19 7.277 19M9 8v8m6-8v8m1 3v2m-8-2v2"/></svg>
                        </div>
                        <h3 class="text-xl font-bold text-brand">Peralatan Lengkap & Modern</h3>
                    </div>
                    <ul class="space-y-3">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Cardio & Strength Equipment Lengkap</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">50+ Alat Fitness Modern Berkualitas</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Area Latihan Luas, Nyaman & Tidak Sesak</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Tersedia Area Functional Training</span>
                        </li>
                    </ul>
                </div>

                <div class="bg-secondary p-6 rounded-2xl shadow-sm border border-gray-100 hover:shadow-md transition-shadow">
                    <div class="flex items-center mb-6">
                        <div class="w-12 h-12 bg-neutral-secondary-soft text-brand rounded-xl flex items-center justify-center mr-4 flex-shrink-0">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path></svg>
                        </div>
                        <h3 class="text-xl font-bold text-brand">Fasilitas Penunjang</h3>
                    </div>
                    <ul class="space-y-3">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Shower Pria & Wanita</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Loker Penyimpanan Barang</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Handuk Khusus Member Personal Training</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Area Istirahat Member</span>
                        </li>
                    </ul>
                </div>

                <div class="bg-secondary p-6 rounded-2xl shadow-sm border border-gray-100 hover:shadow-md transition-shadow">
                    <div class="flex items-center mb-6">
                        <div class="w-12 h-12 bg-neutral-secondary-soft text-brand rounded-xl flex items-center justify-center mr-4 flex-shrink-0">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.828 14.828a4 4 0 01-5.656 0M9 10h.01M15 10h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        </div>
                        <h3 class="text-xl font-bold text-brand">Kenyamanan Member</h3>
                    </div>
                    <ul class="space-y-3">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Free Parkir Mobil & Motor</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Musik & Suasana GYM Nyaman</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Kebersihan Area Gym Terjaga</span>
                        </li>
                    </ul>
                </div>

                <div class="bg-secondary p-6 rounded-2xl shadow-sm border border-gray-100 hover:shadow-md transition-shadow">
                    <div class="flex items-center mb-6">
                        <div class="w-12 h-12 bg-neutral-secondary-soft text-brand rounded-xl flex items-center justify-center mr-4 flex-shrink-0">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z"></path></svg>
                        </div>
                        <h3 class="text-xl font-bold text-brand">Sistem Membership Modern</h3>
                    </div>
                    <ul class="space-y-3">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Absensi Menggunakan Face Recognition (Pindai Wajah)</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Sistem Data Member Terintegrasi</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Jam Operasional Mengikuti Ketentuan Membership</span>
                        </li>
                    </ul>
                </div>

                <div class="bg-secondary p-6 rounded-2xl shadow-sm border border-gray-100 hover:shadow-md transition-shadow">
                    <div class="flex items-center mb-6">
                        <div class="w-12 h-12 bg-neutral-secondary-soft text-brand rounded-xl flex items-center justify-center mr-4 flex-shrink-0">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V4m0 0h4M4 4l5 5m11-1V4m0 0h-4m4 0l-5 5M4 16v4m0 0h4m-4 0l5-5m11 5l-5-5m5 5v-4m0 4h-4"></path></svg>
                        </div>
                        <h3 class="text-xl font-bold text-brand">Akses Area</h3>
                    </div>
                    <ul class="space-y-3">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Akses Area Gym Utama</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-brand mr-3 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span class="text-sm text-white">Akses Area Latihan Tertentu Sesuai Membership</span>
                        </li>
                    </ul>
                </div>
                
            </div>
        </div>
    </div>

    <section id="paket" class="scroll-mt-16 bg-[#101112] py-16 text-white sm:py-24" aria-labelledby="packages-heading">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="max-w-3xl">
                <p class="text-sm font-bold uppercase tracking-[0.25em] text-brand">Pilihan Latihan</p>
                <h2 id="packages-heading" class="mt-3 text-3xl font-extrabold tracking-tight sm:text-4xl">Temukan paket yang sesuai dengan tujuanmu</h2>
                <p class="mt-4 text-base leading-relaxed text-gray-300">Beragam pilihan akses gym dan sesi bersama Personal Trainer. Pilih jenis paket yang paling cocok untuk perjalanan latihanmu.</p>
            </div>

            <div class="mt-10 grid gap-5 md:grid-cols-2">
                <article class="rounded-2xl border border-white/15 bg-[#1d1f20] p-6 sm:p-8">
                    <span class="inline-flex rounded-full bg-brand/15 px-3 py-1 text-xs font-bold uppercase tracking-widest text-brand">Area Gym</span>
                    <h3 class="mt-5 text-2xl font-bold">Gym Reguler</h3>
                    <p class="mt-3 leading-relaxed text-gray-300">Area latihan bersama untuk membangun rutinitas kebugaran sesuai ritme dan targetmu, dengan pilihan paket kunjungan maupun membership.</p>
                </article>
                <article class="rounded-2xl border border-brand/40 bg-[#1d1f20] p-6 sm:p-8">
                    <span class="inline-flex rounded-full bg-brand/15 px-3 py-1 text-xs font-bold uppercase tracking-widest text-brand">Area Gym</span>
                    <h3 class="mt-5 text-2xl font-bold">Private Gym 1-1</h3>
                    <p class="mt-3 leading-relaxed text-gray-300">Area latihan privat satu lawan satu untuk kamu yang menginginkan pengalaman lebih personal dan fokus selama berlatih.</p>
                </article>
            </div>

            @if ($packagesByType->isNotEmpty())
                <div class="mt-14 space-y-12">
                    @foreach (['visit' => ['Kunjungan Harian', 'Akses gym untuk satu kali kunjungan.'], 'gym' => ['Membership Gym', 'Pilihan membership untuk rutinitas latihanmu.'], 'pt' => ['Personal Trainer', 'Pilihan sesi latihan bersama coach.']] as $type => [$title, $description])
                        @if ($packagesByType->has($type))
                            <div>
                                <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-white/15 pb-4">
                                    <div>
                                        <h3 class="text-xl font-bold text-brand sm:text-2xl">{{ $title }}</h3>
                                        <p class="mt-1 text-sm text-gray-400">{{ $description }}</p>
                                    </div>
                                    <span class="text-xs text-gray-400">{{ $packagesByType[$type]->count() }} pilihan</span>
                                </div>
                                <ul class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                    @foreach ($packagesByType[$type] as $package)
                                        <li wire:key="landing-package-{{ $package->id }}" class="rounded-xl border border-white/10 bg-[#1d1f20] p-5 transition-colors hover:border-brand/60">
                                            <div class="mb-4 h-1 w-10 rounded-full bg-brand" aria-hidden="true"></div>
                                            <h4 class="text-lg font-bold leading-snug">{{ $package->name }}</h4>
                                            @if ($type === 'pt')
                                                <div class="mt-4 flex flex-wrap gap-2 text-xs text-gray-300">
                                                    <span class="rounded-full border border-white/15 px-3 py-1">{{ match ($package->category) { 'single' => 'Personal', 'couple' => 'Berdua', 'group' => 'Grup', default => ucfirst($package->category) } }}</span>
                                                    @if ($package->pt_sessions)
                                                        <span class="rounded-full border border-white/15 px-3 py-1">{{ $package->pt_sessions }} sesi</span>
                                                    @endif
                                                </div>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    @endforeach
                </div>
            @else
                <p class="mt-12 rounded-xl border border-white/15 bg-[#1d1f20] p-6 text-gray-300">Belum ada paket yang tersedia saat ini.</p>
            @endif
        </div>
    </section>

    <div id="pelatih" class="bg-neutral-primary py-16 sm:py-24 border-t border-default-medium overflow-hidden scroll-mt-16">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            
            <div class="text-center max-w-3xl mx-auto mb-16">
                <h2 class="text-base font-semibold text-brand tracking-wide uppercase">TIM PELATIH PROFESIONAL</h2>
                <div class="flex justify-center">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 128 128"><path fill="#FDD835" d="m68.05 7.23l13.46 30.7a7.05 7.05 0 0 0 5.82 4.19l32.79 2.94c3.71.54 5.19 5.09 2.5 7.71l-24.7 20.75c-2 1.68-2.91 4.32-2.36 6.87l7.18 33.61c.63 3.69-3.24 6.51-6.56 4.76L67.56 102a7.03 7.03 0 0 0-7.12 0l-28.62 16.75c-3.31 1.74-7.19-1.07-6.56-4.76l7.18-33.61c.54-2.55-.36-5.19-2.36-6.87L5.37 52.78c-2.68-2.61-1.2-7.17 2.5-7.71l32.79-2.94a7.05 7.05 0 0 0 5.82-4.19l13.46-30.7c1.67-3.36 6.45-3.36 8.11-.01"/><path fill="#FFFF8D" d="m67.07 39.77l-2.28-22.62c-.09-1.26-.35-3.42 1.67-3.42c1.6 0 2.47 3.33 2.47 3.33l6.84 18.16c2.58 6.91 1.52 9.28-.97 10.68c-2.86 1.6-7.08.35-7.73-6.13"/><path fill="#F4B400" d="M95.28 71.51L114.9 56.2c.97-.81 2.72-2.1 1.32-3.57c-1.11-1.16-4.11.51-4.11.51l-17.17 6.71c-5.12 1.77-8.52 4.39-8.82 7.69c-.39 4.4 3.56 7.79 9.16 3.97"/></svg>
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 128 128"><path fill="#FDD835" d="m68.05 7.23l13.46 30.7a7.05 7.05 0 0 0 5.82 4.19l32.79 2.94c3.71.54 5.19 5.09 2.5 7.71l-24.7 20.75c-2 1.68-2.91 4.32-2.36 6.87l7.18 33.61c.63 3.69-3.24 6.51-6.56 4.76L67.56 102a7.03 7.03 0 0 0-7.12 0l-28.62 16.75c-3.31 1.74-7.19-1.07-6.56-4.76l7.18-33.61c.54-2.55-.36-5.19-2.36-6.87L5.37 52.78c-2.68-2.61-1.2-7.17 2.5-7.71l32.79-2.94a7.05 7.05 0 0 0 5.82-4.19l13.46-30.7c1.67-3.36 6.45-3.36 8.11-.01"/><path fill="#FFFF8D" d="m67.07 39.77l-2.28-22.62c-.09-1.26-.35-3.42 1.67-3.42c1.6 0 2.47 3.33 2.47 3.33l6.84 18.16c2.58 6.91 1.52 9.28-.97 10.68c-2.86 1.6-7.08.35-7.73-6.13"/><path fill="#F4B400" d="M95.28 71.51L114.9 56.2c.97-.81 2.72-2.1 1.32-3.57c-1.11-1.16-4.11.51-4.11.51l-17.17 6.71c-5.12 1.77-8.52 4.39-8.82 7.69c-.39 4.4 3.56 7.79 9.16 3.97"/></svg>
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 128 128"><path fill="#FDD835" d="m68.05 7.23l13.46 30.7a7.05 7.05 0 0 0 5.82 4.19l32.79 2.94c3.71.54 5.19 5.09 2.5 7.71l-24.7 20.75c-2 1.68-2.91 4.32-2.36 6.87l7.18 33.61c.63 3.69-3.24 6.51-6.56 4.76L67.56 102a7.03 7.03 0 0 0-7.12 0l-28.62 16.75c-3.31 1.74-7.19-1.07-6.56-4.76l7.18-33.61c.54-2.55-.36-5.19-2.36-6.87L5.37 52.78c-2.68-2.61-1.2-7.17 2.5-7.71l32.79-2.94a7.05 7.05 0 0 0 5.82-4.19l13.46-30.7c1.67-3.36 6.45-3.36 8.11-.01"/><path fill="#FFFF8D" d="m67.07 39.77l-2.28-22.62c-.09-1.26-.35-3.42 1.67-3.42c1.6 0 2.47 3.33 2.47 3.33l6.84 18.16c2.58 6.91 1.52 9.28-.97 10.68c-2.86 1.6-7.08.35-7.73-6.13"/><path fill="#F4B400" d="M95.28 71.51L114.9 56.2c.97-.81 2.72-2.1 1.32-3.57c-1.11-1.16-4.11.51-4.11.51l-17.17 6.71c-5.12 1.77-8.52 4.39-8.82 7.69c-.39 4.4 3.56 7.79 9.16 3.97"/></svg>
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 128 128"><path fill="#FDD835" d="m68.05 7.23l13.46 30.7a7.05 7.05 0 0 0 5.82 4.19l32.79 2.94c3.71.54 5.19 5.09 2.5 7.71l-24.7 20.75c-2 1.68-2.91 4.32-2.36 6.87l7.18 33.61c.63 3.69-3.24 6.51-6.56 4.76L67.56 102a7.03 7.03 0 0 0-7.12 0l-28.62 16.75c-3.31 1.74-7.19-1.07-6.56-4.76l7.18-33.61c.54-2.55-.36-5.19-2.36-6.87L5.37 52.78c-2.68-2.61-1.2-7.17 2.5-7.71l32.79-2.94a7.05 7.05 0 0 0 5.82-4.19l13.46-30.7c1.67-3.36 6.45-3.36 8.11-.01"/><path fill="#FFFF8D" d="m67.07 39.77l-2.28-22.62c-.09-1.26-.35-3.42 1.67-3.42c1.6 0 2.47 3.33 2.47 3.33l6.84 18.16c2.58 6.91 1.52 9.28-.97 10.68c-2.86 1.6-7.08.35-7.73-6.13"/><path fill="#F4B400" d="M95.28 71.51L114.9 56.2c.97-.81 2.72-2.1 1.32-3.57c-1.11-1.16-4.11.51-4.11.51l-17.17 6.71c-5.12 1.77-8.52 4.39-8.82 7.69c-.39 4.4 3.56 7.79 9.16 3.97"/></svg>
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 128 128"><path fill="#FDD835" d="m68.05 7.23l13.46 30.7a7.05 7.05 0 0 0 5.82 4.19l32.79 2.94c3.71.54 5.19 5.09 2.5 7.71l-24.7 20.75c-2 1.68-2.91 4.32-2.36 6.87l7.18 33.61c.63 3.69-3.24 6.51-6.56 4.76L67.56 102a7.03 7.03 0 0 0-7.12 0l-28.62 16.75c-3.31 1.74-7.19-1.07-6.56-4.76l7.18-33.61c.54-2.55-.36-5.19-2.36-6.87L5.37 52.78c-2.68-2.61-1.2-7.17 2.5-7.71l32.79-2.94a7.05 7.05 0 0 0 5.82-4.19l13.46-30.7c1.67-3.36 6.45-3.36 8.11-.01"/><path fill="#FFFF8D" d="m67.07 39.77l-2.28-22.62c-.09-1.26-.35-3.42 1.67-3.42c1.6 0 2.47 3.33 2.47 3.33l6.84 18.16c2.58 6.91 1.52 9.28-.97 10.68c-2.86 1.6-7.08.35-7.73-6.13"/><path fill="#F4B400" d="M95.28 71.51L114.9 56.2c.97-.81 2.72-2.1 1.32-3.57c-1.11-1.16-4.11.51-4.11.51l-17.17 6.71c-5.12 1.77-8.52 4.39-8.82 7.69c-.39 4.4 3.56 7.79 9.16 3.97"/></svg>
                </div>
                <p class="mt-2 text-3xl leading-10 font-extrabold tracking-tight text-heading sm:text-4xl">
                    Dipercaya Member dengan Pelayanan & Pendampingan Berkualitas Premium
                </p>
                <p class="mt-4 text-lg text-body">
                    Capai target fitness Anda lebih cepat, aman, dan terarah bersama Personal Trainer berpengalaman dari FRANSGYM.
                </p>
                <p class="mt-4 text-lg text-body">
                    Mulai dari fat loss, muscle building, strength training, hingga pembentukan body goals dengan program latihan yang profesional dan terukur.
                </p>
            </div>

            @if($trainers->count() > 0)
                <div class="grid grid-cols-2 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                    @foreach($trainers as $pt)
                        <div class="bg-white rounded-2xl shadow-sm border border-default overflow-hidden hover:shadow-lg transition-shadow duration-300 flex flex-col">
                            <div class="h-64 bg-gray-200 relative overflow-hidden group">
                                @if($pt->photo)
                                    <img src="{{ asset('storage/' . $pt->photo) }}" alt="{{ $pt->name }}" class="w-full h-full object-cover object-top group-hover:scale-105 transition-transform duration-500">
                                @else
                                    <img src="https://ui-avatars.com/api/?name={{ urlencode($pt->name) }}&background=random&size=400" alt="{{ $pt->name }}" class="w-full h-full object-cover">
                                @endif
                            </div>
                            
                            <div class="p-6 text-center flex-1 flex flex-col justify-center">
                                <h3 class="text-xl font-bold text-heading">{{ $pt->name }}</h3>
                                <div class="w-12 h-1 bg-brand mx-auto my-4 rounded-full opacity-50"></div>
                                <p class="text-sm text-body line-clamp-3">Siap membantu merancang program latihan yang disesuaikan dengan tujuan kebugaran kamu.</p>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="mt-10">
                    {{ $trainers->links(data: ['scrollTo' => false]) }}
                </div>

            @else
                <div class="text-center py-10 bg-white rounded-xl border border-default">
                    <p class="text-body font-medium">Data Personal Trainer sedang diperbarui.</p>
                </div>
            @endif
            
        </div>
    </div>

    <div id="pencapaian" class="bg-[#222222] py-16 sm:py-24 scroll-mt-16">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            
            <div class="mb-12">
                <h2 class="text-2xl sm:text-3xl lg:text-4xl font-extrabold text-white tracking-wide leading-snug">
                    Pencapaian Yang Bisa Kamu Raih <br class="hidden sm:block" />
                    Bersama <span class="text-[#FFD700]">FRANS GYM</span> </h2>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3">
                
                <div class="p-8 text-center border-b border-[#FFD700] lg:border-r flex flex-col items-center">
                    <img src="{{ asset('loss-weight.svg') }}" class="w-12 h-12 text-white mb-6"/>
                    <h3 class="text-lg font-bold text-white tracking-widest uppercase mb-3">Loss Weight</h3>
                    <p class="text-sm text-white leading-relaxed">
                        Turunkan berat badan secara efektif dengan latihan dan pola makan terarah.
                    </p>
                </div>

                <div class="p-8 text-center border-b border-[#FFD700] lg:border-r flex flex-col items-center">
                    <img src="{{ asset('body-shaping.svg') }}" class="w-12 h-12 text-white mb-6"/>
                    <h3 class="text-lg font-bold text-white tracking-widest uppercase mb-3">Body Shaping</h3>
                    <p class="text-sm text-white leading-relaxed">
                        Bentuk tubuh ideal yang proporsional dan estetis.
                    </p>
                </div>

                <div class="p-8 text-center border-b border-[#FFD700] flex flex-col items-center">
                    <img src="{{ asset('muscle-tone.svg') }}" class="w-12 h-12 text-white mb-6"/>
                    <h3 class="text-lg font-bold text-white tracking-widest uppercase mb-3">Muscle Tone</h3>
                    <p class="text-sm text-white leading-relaxed">
                        Perkuat dan perindah definisi otot tubuh Anda.
                    </p>
                </div>

                <div class="p-8 text-center border-b lg:border-b-0 border-[#FFD700] lg:border-r flex flex-col items-center">
                    <img src="{{ asset('mass-gain.svg') }}" class="w-12 h-12 text-white mb-6"/>
                    <h3 class="text-lg font-bold text-white tracking-widest uppercase mb-3">Mass Gain</h3>
                    <p class="text-sm text-white leading-relaxed">
                        Tingkatkan massa otot untuk tubuh yang lebih kekar.
                    </p>
                </div>

                <div class="p-8 text-center border-b lg:border-b-0 border-[#FFD700] lg:border-r flex flex-col items-center">
                    <img src="{{ asset('fitness.svg') }}" class="w-12 h-12 text-white mb-6"/>
                    <h3 class="text-lg font-bold text-white tracking-widest uppercase mb-3">Strength & Performance</h3>
                    <p class="text-sm text-white leading-relaxed">
                        Maksimalkan kekuatan dan kinerja fisik Anda.
                    </p>
                </div>

                <div class="p-8 text-center flex flex-col items-center">
                    <img src="{{ asset('glute-building.svg') }}" class="w-12 h-12 text-white mb-6"/>
                    <h3 class="text-lg font-bold text-white tracking-widest uppercase mb-3">Glute Building</h3>
                    <p class="text-sm text-white leading-relaxed">
                        Bangun core yang kuat untuk postur dan stabilitas optimal.
                    </p>
                </div>

            </div>
        </div>
    </div>

    <footer id="lokasi" class="bg-neutral-900 border-t border-gray-800 scroll-mt-16">
        <div class="max-w-7xl mx-auto py-12 px-4 sm:px-6 lg:py-16 lg:px-8">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-12 lg:gap-8">
                
                <div class="md:col-span-1">
                    <div class="flex items-center space-x-3 mb-6">
                        <img src="{{ asset('icon.png') }}" class="h-8" alt="FRANS GYM Logo" />
                        <span class="text-2xl font-bold text-white tracking-wider">PT FransGym</span>
                    </div>
                    <p class="text-gray-400 text-sm leading-relaxed mb-6">
                        Wujudkan Tubuh Impian Anda bersama FRANS GYM, Mitra Terpercaya dalam Kebugaran. Dengan pengalaman lebih dari 6 tahun, kami menyediakan pelatihan profesional dan program latihan yang dirancang khusus untuk kebutuhan Anda. Bergabunglah dengan komunitas kami dan mulailah perjalanan menuju tubuh yang lebih sehat dan kuat. Siap memulai perubahan?
                    </p>
                </div>

                <div>
                    <h3 class="text-sm font-bold text-white tracking-wider uppercase mb-6">Jam Operasional</h3>
                    <ul class="space-y-4 text-sm text-gray-400">
                        <li class="flex justify-between border-b border-gray-800 pb-3">
                            <span>Senin - Jum’at</span>
                            <span class="text-white font-medium">07.00 - 22.00</span>
                        </li>
                        <li class="flex justify-between border-b border-gray-800 pb-3">
                            <span>Sabtu</span>
                            <span class="text-white font-medium">07.00 - 20.00</span>
                        </li>
                        <li class="flex justify-between border-b border-gray-800 pb-3">
                            <span>Minggu</span>
                            <span class="text-white font-medium">07.00 - 19.00</span>
                        </li>
                    </ul>
                </div>

                <div>
                    <h3 class="text-sm font-bold text-white tracking-wider uppercase mb-6">Lokasi Kami</h3>
                    <div class="flex items-start space-x-3 text-gray-400 text-sm leading-relaxed">
                        <svg class="flex-shrink-0 w-6 h-6 text-brand mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.243-4.243a8 8 0 1111.314 0z"></path>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path>
                        </svg>
                        <span>Jl. Intan Sari No.02, Simpang III Sipin, Kec. Kota Baru, Kota Jambi, Jambi.</span>
                    </div>
                </div>

            </div>

            <div class="mt-12 border-t border-gray-800 pt-8 flex flex-col md:flex-row justify-between items-center">
                <p class="text-gray-500 text-sm text-center md:text-left">
                    &copy; {{ date('Y') }} PT FransGym. All rights reserved.
                </p>
            </div>
        </div>
    </footer>

</div>
