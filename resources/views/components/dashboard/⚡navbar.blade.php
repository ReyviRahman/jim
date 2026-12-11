<?php

use Livewire\Component;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use App\Models\Shift;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;

new class extends Component {
    public bool $showShiftModal = false;
    public string $selectedShift = '';

    #[Computed]
    public function pendingOperationalCount(): int
    {
        abort_unless(Auth::user()?->role === 'admin', 403);

        return $this->pendingBeverageCount + $this->pendingMembershipCount + $this->pendingAddonCount + $this->pendingGymExpenseCount + $this->pendingBeverageExpenseCount;
    }

    #[Computed]
    public function pendingBeverageCount(): int
    {
        abort_unless(Auth::user()?->role === 'admin', 403);
        return \App\Models\BeverageOperationalRequest::where('status', 'pending')->count();
    }

    #[Computed]
    public function pendingMembershipCount(): int
    {
        abort_unless(Auth::user()?->role === 'admin', 403);
        return \App\Models\MembershipOperationalRequest::where('status', 'pending')->count();
    }

    #[Computed]
    public function pendingAddonCount(): int
    {
        abort_unless(Auth::user()?->role === 'admin', 403);
        return \App\Models\MembershipAddon::where('approval_status', 'pending')->count();
    }

    #[On('operational-approvals-updated')]
    #[On('expense-approvals-updated')]
    #[On('addon-approvals-updated')]
    public function refreshOperationalApprovals(): void
    {
        if (Auth::user()?->role !== 'admin') {
            return;
        }
        unset($this->pendingOperationalCount, $this->pendingBeverageCount, $this->pendingMembershipCount, $this->pendingAddonCount, $this->pendingGymExpenseCount, $this->pendingBeverageExpenseCount);
    }

    #[Computed]
    public function pendingGymExpenseCount(): int
    {
        abort_unless(Auth::user()?->role === 'admin', 403);
        return \App\Models\ExpenseRequest::where('source', 'gym')->where('status', 'pending')->count();
    }

    #[Computed]
    public function pendingBeverageExpenseCount(): int
    {
        abort_unless(Auth::user()?->role === 'admin', 403);
        return \App\Models\ExpenseRequest::where('source', 'beverage')->where('status', 'pending')->count();
    }

    #[Computed]
    public function shifts(): Collection
    {
        abort_unless(in_array(Auth::user()?->role, ['kasir_gym', 'manager_offline'], true), 403);

        return Shift::query()->forRole(Auth::user()->role)->whereIn('name', ['Pagi', 'Siang'])->orderBy('start_time')->orderBy('id')->get();
    }

    public function openShiftModal(): void
    {
        abort_unless(in_array(Auth::user()?->role, ['kasir_gym', 'manager_offline'], true), 403);
        $this->selectedShift = (string) (Auth::user()->shift ?? '');
        $this->showShiftModal = true;
    }

    public function closeShiftModal()
    {
        $this->showShiftModal = false;
        $this->resetValidation();
    }

    public function saveShift()
    {
        abort_unless(in_array(Auth::user()?->role, ['kasir_gym', 'manager_offline'], true), 403);
        $this->validate([
            'selectedShift' => ['required', 'integer', Rule::exists('shifts', 'id')->where('role', Auth::user()->role)->whereIn('name', ['Pagi', 'Siang'])],
        ]);

        Auth::user()->update(['shift' => $this->selectedShift]);

        return $this->redirect(url()->previous());
    }

    public function logout()
    {
        Auth::logout();
        session()->invalidate();
        session()->regenerateToken();

        return $this->redirect('/login');
    }

    #[On('profile-updated')]
    public function refreshProfile(): void
    {
        Auth::user()?->refresh();
    }
};
?>

<nav class="fixed top-0 z-50 w-full bg-black border-b border-default">
    <div class="px-3 py-3 lg:px-5 lg:pl-3">
        <div class="flex items-center justify-between">
            <div class="flex items-center justify-start rtl:justify-end">
                <button data-sidebar-toggle="top-bar-sidebar" aria-controls="top-bar-sidebar" aria-expanded="false" type="button" class="text-brand bg-transparent box-border border border-transparent hover:bg-neutral-secondary-medium focus:ring-4 focus:ring-neutral-tertiary font-medium leading-5 rounded-md text-sm p-2 focus:outline-none">
                    <span class="sr-only" data-sidebar-toggle-label>Buka sidebar</span>
                    <svg class="w-6 h-6" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24">
                        <path stroke="currentColor" stroke-linecap="round" stroke-width="2" d="M5 7h14M5 12h14M5 17h10"/>
                    </svg>
                </button>
                <a href="/" class="flex items-center ms-2 md:me-24" wire:navigate>
                    <img src="{{ asset('icon.png') }}" class="size-10 shrink-0 object-contain me-3" alt="FRANS GYM Logo" />
                    <span class="flex flex-col gap-0.5 whitespace-nowrap text-brand">
                        <span class="text-lg font-semibold leading-5">FRANS GYM</span>
                        <span class="flex flex-col text-[8px] font-medium uppercase leading-[9px] tracking-[0.25em] text-white">
                            <span>NEVER BACK DOWN</span>
                            <span>STAY DEDICATED</span>
                        </span>
                    </span>
                </a>
            </div>
            <div class="flex items-center">
                @auth
                    <div class="sm:ms-4 ms-auto flex items-center md:order-2 space-x-3 md:space-x-0 rtl:space-x-reverse">
                        @if(in_array(Auth::user()->role, ['kasir_gym', 'manager_offline'], true))
                            <button type="button" wire:click="openShiftModal"
                                class="inline-flex items-center gap-1.5 me-2 sm:me-3 px-2 sm:px-3 py-1.5 text-sm font-medium text-brand bg-black border border-default-medium rounded-md hover:bg-neutral-tertiary-medium focus:ring-4 focus:ring-brand focus:outline-none">
                                <svg class="w-4 h-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/>
                                </svg>
                                <span class="hidden sm:inline">
                                    @if(Auth::user()->shift)
                                        Shift: {{ Auth::user()->assignedShift?->name }}
                                    @else
                                        Pilih Shift
                                    @endif
                                </span>
                            </button>
                        @endif
                        @if(Auth::user()->role === 'admin')
                            <div x-data="{ approvalMenuOpen: false }" class="relative" @keydown.escape.window="approvalMenuOpen = false" @click.outside="approvalMenuOpen = false" wire:poll.30s.visible="refreshOperationalApprovals">
                            <button type="button" @click="approvalMenuOpen = !approvalMenuOpen" :aria-expanded="approvalMenuOpen" aria-controls="operational-approval-menu"
                                aria-label="Approval, {{ $this->pendingOperationalCount }} pengajuan menunggu"
                                title="Approval"
                                class="relative me-2 sm:me-3 inline-flex shrink-0 items-center gap-2 rounded-md border border-default-medium px-2 py-2 text-sm font-medium text-brand focus:outline-none focus:ring-2 focus:ring-brand">
                                <svg class="size-5 shrink-0" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H5v15h14V5h-4M9 3h6v4H9V3Zm0 11 2 2 4-4" />
                                </svg>
                                <span class="hidden lg:inline">Approval</span>
                                @if($this->pendingOperationalCount > 0)
                                    <span data-operational-approval-badge class="inline-flex min-w-5 items-center justify-center rounded-full bg-red-600 px-1.5 py-0.5 text-xs font-bold text-white">{{ $this->pendingOperationalCount }}</span>
                                @endif
                            </button>
                            <div id="operational-approval-menu" x-show="approvalMenuOpen" x-cloak class="absolute right-0 mt-2 w-64 max-w-[calc(100vw-2rem)] rounded-md border border-default-medium bg-black p-2 text-sm text-white shadow-lg">
                                <a href="{{ route('admin.beverages.pos', ['approval' => 'pending', 'approvalPage' => 1]) }}#operational-approvals" wire:navigate class="flex items-center justify-between gap-3 rounded p-3 hover:bg-neutral-tertiary-medium hover:text-heading focus:outline-none focus:ring-2 focus:ring-brand">
                                    <span>Operasional Minuman</span><span>{{ $this->pendingBeverageCount }}</span>
                                </a>
                                <a href="{{ route('admin.riwayat.index', ['approval' => 'pending', 'membershipApprovalPage' => 1]) }}#membership-operational-approvals" wire:navigate class="flex items-center justify-between gap-3 rounded p-3 hover:bg-neutral-tertiary-medium hover:text-heading focus:outline-none focus:ring-2 focus:ring-brand">
                                    <span>Operasional Membership</span><span>{{ $this->pendingMembershipCount }}</span>
                                </a>
                                <a href="{{ route('admin.riwayat.index', ['addonApproval' => 'pending', 'addonApprovalPage' => 1]) }}#membership-addon-approvals" wire:navigate class="flex items-center justify-between gap-3 rounded p-3 hover:bg-neutral-tertiary-medium hover:text-heading focus:outline-none focus:ring-2 focus:ring-brand">
                                    <span>Approval Add-on</span><span>{{ $this->pendingAddonCount }}</span>
                                </a>
                                <a href="{{ route('admin.pengeluaran.index', ['expenseApprovalPage' => 1]) }}#expense-approvals" wire:navigate class="flex items-center justify-between gap-3 rounded p-3 hover:bg-neutral-tertiary-medium hover:text-heading focus:outline-none focus:ring-2 focus:ring-brand">
                                    <span>Pengeluaran Gym</span><span>{{ $this->pendingGymExpenseCount }}</span>
                                </a>
                                <a href="{{ route('admin.beverages.pos', ['expenseApprovalPage' => 1]) }}#expense-approvals" wire:navigate class="flex items-center justify-between gap-3 rounded p-3 hover:bg-neutral-tertiary-medium hover:text-heading focus:outline-none focus:ring-2 focus:ring-brand">
                                    <span>Pengeluaran Minuman</span><span>{{ $this->pendingBeverageExpenseCount }}</span>
                                </a>
                                <div class="mt-2 border-t border-default-medium pt-2">
                                    <a href="{{ route('admin.operasional-pengeluaran.index') }}" wire:navigate @click="approvalMenuOpen = false" class="block rounded p-3 hover:bg-neutral-tertiary-medium hover:text-heading focus:outline-none focus:ring-2 focus:ring-brand">
                                        Operasional &amp; Pengeluaran
                                    </a>
                                </div>
                            </div>
                            </div>
                        @endif
                        <button type="button"
                            class="flex text-sm bg-black rounded-full md:me-0 focus:ring-4 focus:ring-brand"
                            id="user-menu-button" aria-expanded="false" data-dropdown-toggle="user-dropdown"
                            data-dropdown-placement="bottom">
                            <span class="sr-only">Open user menu</span>
                            @if(Auth::user()->photo)
                                <img class="w-8 h-8 rounded-full object-cover" src="{{ asset('storage/' . Auth::user()->photo) }}" alt="{{ Auth::user()->name }}">
                            @else
                                <img class="w-8 h-8 rounded-full object-cover" src="https://ui-avatars.com/api/?name={{ urlencode(Auth::user()->name) }}&background=random" alt="{{ Auth::user()->name }}">
                            @endif
                        </button>
                        <div class="z-50 hidden bg-black border border-default-medium rounded-base shadow-lg w-44"
                            id="user-dropdown">
                            <div class="px-4 py-3 text-sm border-b border-default">
                                <span class="block text-brand font-medium">{{ Auth::user()->name }}</span>
                                <span class="block text-white truncate">{{ Auth::user()->email }}</span>
                            </div>
                            <ul class="p-2 text-sm text-white font-medium" aria-labelledby="user-menu-button">
                                @if(Auth::user()->role === 'admin')
                                    <li>
                                        <a href="{{ route('admin.whatsapp.settings') }}" wire:navigate
                                            class="inline-flex items-center w-full p-2 hover:bg-neutral-tertiary-medium hover:text-heading rounded">Pengaturan WhatsApp</a>
                                    </li>
                                @endif
                                <li>
                                    <button type="button" 
                                        wire:click="logout"
                                        wire:loading.attr="disabled"
                                        wire:target="logout"
                                        class="inline-flex items-center w-full p-2 hover:bg-neutral-tertiary-medium hover:text-heading rounded disabled:opacity-50 disabled:cursor-not-allowed">
                                        
                                        <span wire:loading.remove wire:target="logout">Sign out</span>
                                        
                                        <span wire:loading wire:target="logout" class="flex items-center">
                                            <svg class="animate-spin -ml-1 mr-2 h-4 w-4 text-current" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                            </svg>
                                            Signing out...
                                        </span>
                                        
                                    </button>
                                </li>
                            </ul>
                        </div>
                    </div>
                @endauth
            </div>
        </div>
    </div>

    @if(in_array(Auth::user()?->role, ['kasir_gym', 'manager_offline'], true) && $showShiftModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center w-full h-full overflow-y-auto bg-gray-900/50 backdrop-blur-sm">
            <div class="relative w-full max-w-sm p-4 bg-white rounded-lg shadow sm:p-5">
                <div class="flex items-center justify-between pb-4 mb-4 border-b rounded-t border-gray-200">
                    <h3 class="text-lg font-semibold text-gray-900">Ubah Shift</h3>
                    <button type="button" wire:click="closeShiftModal" class="text-gray-400 bg-transparent hover:bg-gray-200 hover:text-gray-900 rounded-lg text-sm p-1.5 ml-auto inline-flex items-center">
                        <svg aria-hidden="true" class="w-5 h-5" fill="currentColor" viewBox="0 0 20 20" xmlns="http://www.w3.org/2000/svg">
                            <path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd"></path>
                        </svg>
                        <span class="sr-only">Tutup modal</span>
                    </button>
                </div>

                <div class="grid grid-cols-2 gap-3 mb-5">
                    @forelse ($this->shifts as $availableShift)
                        <button type="button" wire:key="navbar-shift-{{ $availableShift->id }}" wire:click="$set('selectedShift', '{{ $availableShift->id }}')"
                            class="px-4 py-3 text-sm font-medium border rounded-lg focus:outline-none focus:ring-4 {{ $selectedShift === (string) $availableShift->id ? 'bg-brand text-secondary border-brand' : 'bg-white text-gray-700 border-gray-200 hover:bg-gray-50' }}">
                            {{ $availableShift->name }}
                            <span class="block text-xs">{{ substr($availableShift->start_time, 0, 5) }}–{{ substr($availableShift->end_time, 0, 5) }}</span>
                        </button>
                    @empty
                        <p class="col-span-2 text-sm text-gray-500">Belum ada shift untuk role Anda.</p>
                    @endforelse
                </div>
                @error('selectedShift') <span class="text-xs text-red-500 mb-4 block">{{ $message }}</span> @enderror

                <div class="flex items-center gap-3 justify-end">
                    <button type="button" wire:click="closeShiftModal" class="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 focus:ring-4 focus:ring-gray-100 focus:outline-none">
                        Batal
                    </button>
                    <button type="button" wire:click="saveShift" wire:loading.attr="disabled" class="px-4 py-2 text-sm font-medium text-secondary bg-brand rounded-lg hover:bg-yellow-300 focus:ring-4 focus:ring-brand focus:outline-none disabled:opacity-50">
                        <span wire:loading.remove wire:target="saveShift">Simpan</span>
                        <span wire:loading wire:target="saveShift">Menyimpan...</span>
                    </button>
                </div>
            </div>
        </div>
    @endif
</nav>
