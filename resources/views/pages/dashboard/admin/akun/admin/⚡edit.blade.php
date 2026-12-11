<?php

namespace App\Livewire\Admin;

use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\WithFileUploads;
use App\Models\User;
use App\Models\Shift;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

new #[Layout('layouts::admin')] class extends Component
{
    use WithFileUploads;

    #[Locked]
    public $userId;
    public $name = '';
    public $age = '';
    public $gender = 'Laki-laki';
    public $phone = '';
    public $email = '';
    public $hikvision_employee_no = null;
    public $role = 'kasir_gym';
    public $shift = null;
    public $is_sales_online = false;
    public bool $is_head_coach = false;
    public $alamat = '';

    public $photo = null;
    public $existingPhoto = null;
    public $password = '';

    protected function rules()
    {
        return [
            'name' => 'required|min:3',
            'age' => 'required|integer|min:10',
            'gender' => 'required|in:Laki-laki,Perempuan',
            'phone' => 'required|numeric|unique:users,phone,' . $this->userId . ',id,deleted_at,NULL',
            'email' => 'required|email|unique:users,email,' . $this->userId . ',id,deleted_at,NULL',
            'hikvision_employee_no' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('users', 'hikvision_employee_no')->withoutTrashed()->ignore($this->userId),
            ],
            'role' => ['required', Rule::in(array_keys($this->roleOptions))],
            'shift' => ['nullable', 'integer', Rule::exists('shifts', 'id')->where('role', $this->role)],
            'alamat' => 'required|string',
            'is_sales_online' => 'required|boolean',
            'password' => 'nullable|min:6',
            'photo' => 'nullable|image|max:10048',
        ];
    }

    #[Computed]
    public function roleOptions(): array
    {
        $roles = [
            'kasir_gym' => 'Kasir Gym',
            'kasir_minum' => 'Kasir Minuman',
            'pt' => 'Personal Trainer',
            'sales' => 'Sales',
            'cleaning_service' => 'Cleaning Service',
        ];

        if (auth()->user()?->role === 'admin') {
            $roles['manager_offline'] = 'Manager Offline';
        }

        if (User::findOrFail($this->userId)->role === 'admin') {
            return ['admin' => 'Manager'] + $roles;
        }

        return $roles;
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

    public function mount(User $user)
    {
        $this->userId = $user->id;
        $this->name = $user->name;
        $this->age = $user->age;
        $this->gender = $user->gender;
        $this->phone = $user->phone;
        $this->role = $user->role;
        $this->is_head_coach = $user->isHeadCoach();
        $this->shift = $user->shift;
        $this->is_sales_online = $user->is_sales_online;
        $this->email = $user->email;
        $this->hikvision_employee_no = $user->hikvision_employee_no;
        $this->alamat = $user->address;
        $this->existingPhoto = $user->photo;
    }

    public function update()
    {
        $this->hikvision_employee_no = filled($this->hikvision_employee_no)
            ? trim($this->hikvision_employee_no)
            : null;

        $this->validate();

        $user = User::findOrFail($this->userId);
        if (auth()->user()?->role === 'admin') {
            $user->is_head_coach = $this->role === 'pt' && $this->is_head_coach;
        } else {
            abort_if(in_array($user->role, ['admin', 'manager_offline'], true) || $this->is_head_coach !== $user->isHeadCoach()
                || ($user->isHeadCoach() && $this->role !== 'pt'), 403);
        }
        $previousRole = $user->role;

        if ($this->photo) {
            if ($user->photo) {
                Storage::disk('public')->delete($user->photo);
            }
            $photoPath = $this->photo->store('profile-photos', 'public');
            $user->photo = $photoPath;
        }

        $user->name = $this->name;
        $user->age = $this->age;
        $user->gender = $this->gender;
        $user->phone = $this->phone;
        $user->email = $this->email;
        $user->hikvision_employee_no = $this->hikvision_employee_no;
        $user->role = $this->role;
        $user->is_sales_online = $this->is_sales_online;
        $user->address = $this->alamat;

        $user->shift = filled($this->shift) ? (int) $this->shift : null;

        if ($this->role === 'pt') {
            $user->occupation = 'Personal Trainer';
        }

        if ($this->role === 'cleaning_service' && ! in_array($previousRole, ['sales', 'cleaning_service'], true)) {
            $user->password = Hash::make(Str::random(32));
        } elseif (! empty($this->password)) {
            $user->password = Hash::make($this->password);
        }

        $user->save();

        session()->flash('success', 'Data akun berhasil diperbarui!');

        return $this->redirectRoute('admin.akun.admin.index', navigate: true);
    }
};
?>

<div>
    <h1 class="text-3xl text-center font-semibold mb-6">Edit Akun</h1>

    <form wire:submit.prevent="update">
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
                @elseif ($existingPhoto)
                    <div class="mb-3">
                        <img src="{{ asset('storage/' . $existingPhoto) }}" class="w-20 h-20 object-cover rounded-full border border-gray-300">
                    </div>
                @endif

                <input class="cursor-pointer bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand block w-full shadow-xs placeholder:text-body" type="file" id="photo" wire:model="photo" accept="image/*">

                <div wire:loading wire:target="photo" class="text-sm text-gray-500 mt-1">Mengunggah gambar...</div>
                <p class="text-xs text-gray-500 mt-1">Biarkan kosong jika tidak ingin mengubah foto profil.</p>
                @error('photo') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
            </div>

            <div class="mb-4">
                <label for="name" class="block mb-2.5 text-sm font-medium text-heading">Nama Lengkap</label>
                <input type="text" id="name" wire:model="name"
                    class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 shadow-xs placeholder:text-body"
                    placeholder="Masukkan Nama" required />
                @error('name') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div class="mb-4">
                <label for="phone" class="block mb-2.5 text-sm font-medium text-heading">No HP / WhatsApp</label>
                <input type="number" id="phone" wire:model='phone'
                    class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 shadow-xs placeholder:text-body"
                    placeholder="Masukkan No HP" required />
                @error('phone') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div class="mb-4">
                <label for="gender" class="block mb-2.5 text-sm font-medium text-heading">Jenis Kelamin</label>
                <select id="gender" wire:model='gender'
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body">
                    <option value="Laki-laki">Laki-laki</option>
                    <option value="Perempuan">Perempuan</option>
                </select>
                @error('gender') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div class="mb-4">
                <label for="age" class="block mb-2.5 text-sm font-medium text-heading">Usia</label>
                <input type="number" id="age" wire:model='age'
                    class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 shadow-xs placeholder:text-body"
                    placeholder="Masukkan Usia" required />
                @error('age') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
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
                        @foreach ($this->roleOptions as $value => $label)
                            <option value="{{ $value }}" wire:key="role-option-{{ $value }}">{{ $label }}</option>
                        @endforeach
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
                <input type="email" id="email" wire:model='email'
                    class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 shadow-xs placeholder:text-body"
                    placeholder="Masukkan Email" required />
                @error('email') <span class="text-red-500 text-sm block mt-1">{{ $message }}</span> @enderror
            </div>

            <div class="mb-4 sm:col-span-2">
                <label for="hikvision_employee_no" class="block mb-2.5 text-sm font-medium text-heading">Hikvision Employee ID</label>
                <input type="text" id="hikvision_employee_no" wire:model="hikvision_employee_no"
                    class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 shadow-xs placeholder:text-body"
                    placeholder="Contoh: 1117" autocomplete="off" />
                <p class="mt-1 text-xs text-gray-500">Kosongkan jika akun belum terhubung ke perangkat Hikvision.</p>
                @error('hikvision_employee_no') <span class="block mt-1 text-sm text-red-500">{{ $message }}</span> @enderror
            </div>

            <div x-data="{ show: false, currentRole: @entangle('role') }">
                <label for="password" class="block mb-2.5 text-sm font-medium text-heading" x-show="!['sales', 'cleaning_service'].includes(currentRole)">Password (Opsional)</label>

                <div class="relative">
                    <input :type="show ? 'text' : 'password'" id="password" wire:model="password"
                        class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:accent focus:border-brand block w-full px-3 py-2.5 pr-10 shadow-xs placeholder:text-body"
                        placeholder="Kosongkan jika tidak diubah" x-show="!['sales', 'cleaning_service'].includes(currentRole)" />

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

        <button type="submit"
            wire:loading.attr="disabled"
            class="mt-6 text-heading cursor-pointer bg-brand box-border border border-transparent hover:bg-heading hover:text-white focus:ring-4 focus:accent-medium shadow-xs font-medium leading-5 rounded-base text-sm px-4 py-2.5 focus:outline-none w-full disabled:opacity-50 disabled:cursor-not-allowed">

            <svg wire:loading wire:target="update" class="animate-spin h-5 w-5 inline-block mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
            </svg>

            <span wire:loading.remove wire:target="update">Simpan Perubahan</span>
            <span wire:loading wire:target="update">Menyimpan...</span>
        </button>
    </form>
</div>
