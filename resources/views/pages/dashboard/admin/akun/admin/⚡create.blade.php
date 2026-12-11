<?php

namespace App\Livewire\Admin;

use Livewire\Component;
use Livewire\Attributes\Validate;
use Livewire\Attributes\Layout;
use Livewire\WithFileUploads;
use App\Models\User;
use App\Models\Shift;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

new #[Layout('layouts::admin')] class extends Component
{
    use WithFileUploads;

    #[Validate('nullable|image|max:10048')]
    public $photo = null;

    #[Validate('required|string|min:3')]
    public $name = '';

    #[Validate('required|in:Laki-laki,Perempuan')]
    public $gender = 'Laki-laki';

    #[Validate('required|integer|min:10')]
    public $age = '';

    #[Validate('required|numeric|unique:users,phone,NULL,id,deleted_at,NULL')]
    public $phone = '';

    #[Validate('required|date')]
    public $joined_at;

    #[Validate('required|string')]
    public $alamat = '';

    #[Validate('required|email|unique:users,email,NULL,id,deleted_at,NULL')]
    public $email = '';

    #[Validate('required_unless:role,sales,cleaning_service|min:6')]
    public $password = '';

    #[Validate('required|in:kasir_gym,manager_offline,kasir_minum,pt,sales,cleaning_service')]
    public $role = 'kasir_gym';

    public $shift = null;

    #[Validate('required|boolean')]
    public $is_sales_online = false;
    public bool $is_head_coach = false;

    protected function rules(): array
    {
        return [
            'shift' => ['nullable', 'integer', Rule::exists('shifts', 'id')->where('role', $this->role)],
        ];
    }

    #[Computed]
    public function shifts(): Collection
    {
        return Shift::query()->forRole($this->role)->orderBy('start_time')->orderBy('id')->get();
    }

    public function updatedRole(): void
    {
        $this->shift = null;
        unset($this->shifts);
        $this->resetValidation('shift');
    }

    public function mount()
    {
        $this->joined_at = date('Y-m-d');
    }

    public function store()
    {
        $this->validate();

        abort_if(($this->is_head_coach || $this->role === 'manager_offline') && auth()->user()?->role !== 'admin', 403);
        $photoPath = null;
        if ($this->photo) {
            $photoPath = $this->photo->store('profile-photos', 'public');
        }

        $userData = [
            'name'      => $this->name,
            'gender'    => $this->gender,
            'age'       => $this->age,
            'phone'     => $this->phone,
            'joined_at' => $this->joined_at,
            'address'   => $this->alamat,
            'email'     => $this->email,
            'photo'     => $photoPath,
            'is_active' => true,
            'is_sales_online' => $this->is_sales_online,
            'role'      => $this->role,
            'shift'     => filled($this->shift) ? (int) $this->shift : null,
        ];

        if ($this->role === 'pt') {
            $userData['occupation'] = 'Personal Trainer';
            $userData['password'] = Hash::make($this->password);
        } elseif ($this->role === 'sales') {
            $userData['password'] = Hash::make('12345678');
        } elseif ($this->role === 'cleaning_service') {
            $userData['password'] = Hash::make(Str::random(32));
        } else {
            $userData['password'] = Hash::make($this->password);
        }

        $user = new User($userData);
        $user->is_head_coach = $this->role === 'pt' && $this->is_head_coach;
        $user->save();

        session()->flash('success', 'Akun berhasil dibuat!');
        return $this->redirectRoute('admin.akun.admin.index', navigate: true);
    }
};
?>

<div>
    @if (session()->has('success'))
        <div class="mb-4 p-4 text-sm text-green-800 rounded-lg bg-green-50">
            {{ session('success') }}
        </div>
    @endif
    <h1 class="text-3xl text-center font-semibold mb-6">Buat Akun</h1>
    <form wire:submit="store">
        @if ($role === 'pt' && auth()->user()?->role === 'admin')
            <label class="mb-6 flex items-center gap-3 text-sm font-semibold">
                <input type="checkbox" wire:model="is_head_coach" class="h-4 w-4 rounded border-gray-300">
                Head Coach
            </label>
        @endif
        @if ($role === 'sales')
        <div class="mb-6 rounded-lg border border-gray-200 p-4" wire:key="sales-online-option">
            <label for="is_sales_online" class="flex items-center gap-3 text-sm font-semibold">
                <input id="is_sales_online" type="checkbox" wire:model="is_sales_online" class="h-4 w-4 rounded border-gray-300">
                Sales online
            </label>
            <p class="mt-2 text-sm text-gray-500">Aktifkan untuk menyembunyikan akun ini dari rekap absensi karyawan.</p>
            @error('is_sales_online') <span class="text-sm text-red-500">{{ $message }}</span> @enderror
        </div>
        @endif
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">

            <div class="mb-4 sm:col-span-2">
                <label for="photo" class="block mb-2.5 text-sm font-medium text-heading">Foto Profil (Opsional)</label>

                @if ($photo)
                    <div class="mb-3">
                        <img src="{{ $photo->temporaryUrl() }}" class="w-20 h-20 object-cover rounded-full border border-gray-300">
                    </div>
                @endif

                <input class="cursor-pointer bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand block w-full shadow-xs placeholder:text-body" type="file" id="photo" wire:model="photo" accept="image/*">

                <div wire:loading wire:target="photo" class="text-sm text-gray-500 mt-1">Mengunggah gambar...</div>

                @error('photo') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div class="mb-4">
                <label for="name" class="block mb-2.5 text-sm font-medium text-heading">Nama</label>
                <input type="text" id="name" wire:model="name"
                    class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 shadow-xs placeholder:text-body"
                    placeholder="Masukkan Nama" required />
                @error('name') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div class="mb-4">
                <label for="gender" class="block mb-2.5 text-sm font-medium text-heading">Jenis Kelamin</label>
                <select id="gender" name="gender" wire:model="gender"
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body">
                    <option value="Laki-laki">Laki-laki</option>
                    <option value="Perempuan">Perempuan</option>
                </select>
                @error('gender') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div class="mb-4">
                <label for="age" class="block mb-2.5 text-sm font-medium text-heading">Usia</label>
                <input type="number" id="age" wire:model="age"
                    class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 shadow-xs placeholder:text-body"
                    placeholder="Masukkan Usia" required />
                @error('age') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div class="mb-4">
                <label for="phone" class="block mb-2.5 text-sm font-medium text-heading">No HP / WhatsApp</label>
                <input type="number" id="phone" wire:model="phone"
                    class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 shadow-xs placeholder:text-body"
                    placeholder="Masukkan No HP" required />
                @error('phone') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div class="mb-4">
                <label for="alamat" class="block mb-2.5 text-sm font-medium text-heading">Alamat</label>
                <input type="text" id="alamat" wire:model="alamat"
                    class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 shadow-xs placeholder:text-body"
                    placeholder="Masukkan Alamat" required />
                @error('alamat') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div x-data="{ currentRole: @entangle('role') }" class="mb-4 sm:col-span-2 grid grid-cols-1 sm:grid-cols-2 gap-4">

                <div>
                    <label for="role" class="block mb-2.5 text-sm font-medium text-heading">Role Akses</label>
                    <select id="role" wire:model.live='role'
                        class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body">
                        <option value="kasir_gym">Kasir Gym</option>
                        @if (auth()->user()?->role === 'admin')
                            <option value="manager_offline">Manager Offline</option>
                        @endif
                        <option value="kasir_minum">Kasir Minuman</option>
                        <option value="pt">Personal Trainer</option>
                        <option value="sales">Sales</option>
                        <option value="cleaning_service">Cleaning Service</option>
                    </select>
                    @error('role') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label for="shift" class="block mb-2.5 text-sm font-medium text-heading">Jadwal Shift</label>
                    <select id="shift" wire:model='shift' wire:key="shift-options-{{ $role }}"
                        class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body">
                        <option value="">-- Pilih Shift --</option>
                        @foreach ($this->shifts as $availableShift)
                            <option value="{{ $availableShift->id }}" wire:key="shift-{{ $availableShift->id }}">{{ $availableShift->name }} ({{ substr($availableShift->start_time, 0, 5) }}–{{ substr($availableShift->end_time, 0, 5) }})</option>
                        @endforeach
                    </select>
                    @error('shift') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                </div>
            </div>

            <div class="mb-4 sm:col-span-2">
                <label for="email" class="block mb-2.5 text-sm font-medium text-heading">Email</label>
                <input type="email" id="email" wire:model="email"
                    class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 shadow-xs placeholder:text-body"
                    placeholder="Masukkan Email" required />
                @error('email') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div x-data="{ show: false, currentRole: @entangle('role') }" class="mb-4 sm:col-span-2">
                <label for="password" class="block mb-2.5 text-sm font-medium text-heading" x-show="!['sales', 'cleaning_service'].includes(currentRole)">Password</label>

                <div class="relative">
                    <input :type="show ? 'text' : 'password'" id="password" wire:model="password"
                        class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 pr-10 shadow-xs placeholder:text-body"
                        placeholder="•••••••••" :required="!['sales', 'cleaning_service'].includes(currentRole)" x-show="!['sales', 'cleaning_service'].includes(currentRole)" />

                    <button type="button" @click="show = !show"
                        class="absolute inset-y-0 right-0 flex items-center pr-3 text-gray-400 hover:text-brand focus:outline-none" x-show="!['sales', 'cleaning_service'].includes(currentRole)">

                        <svg x-show="!show" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-5 h-5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                        </svg>

                        <svg x-show="show" style="display: none;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-5 h-5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.45 10.45 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.523 10.523 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21m-3.228-3.228l-3.65-3.65m0 0a3 3 0 10-4.243-4.243m4.242 4.242L9.88 9.88" />
                        </svg>
                    </button>
                </div>

                @error('password') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div class="mb-4 sm:col-span-2">
            </div>
        </div>

        <button type="submit" wire:loading.attr="disabled"
            class="mt-4 text-heading cursor-pointer bg-brand box-border border border-transparent hover:bg-heading hover:text-white focus:ring-4 focus:accent-medium shadow-xs font-medium leading-5 rounded-base text-sm px-4 py-2.5 focus:outline-none w-full mb-3 disabled:opacity-50 disabled:cursor-not-allowed">

            <svg wire:loading wire:target="store" class="animate-spin h-5 w-5 inline-block mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
            </svg>

            <span wire:loading.remove wire:target="store">Daftarkan Akun</span>
            <span wire:loading wire:target="store">Memproses...</span>
        </button>
    </form>
</div>
