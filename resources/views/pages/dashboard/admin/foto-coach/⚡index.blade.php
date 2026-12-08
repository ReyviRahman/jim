<?php

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::admin')] #[Title('Foto Coach')] class extends Component
{
    public string $search = '';

    public string $visibilityFilter = 'all';

    public function boot(): void
    {
        $this->authorizeManager();
    }

    public function setVisibilityFilter(string $filter): void
    {
        $this->authorizeManager();

        $this->visibilityFilter = in_array($filter, ['all', 'visible', 'hidden'], true)
            ? $filter
            : 'all';
    }

    public function togglePhotoVisibility(int $coachId): void
    {
        $this->authorizeManager();

        $coach = User::query()
            ->where('role', 'pt')
            ->where('is_active', true)
            ->findOrFail($coachId);

        $coach->show_in_member_coaches = ! $coach->show_in_member_coaches;
        $coach->save();

        unset($this->coaches, $this->summary);

        session()->flash(
            'success',
            $coach->show_in_member_coaches
                ? "Foto {$coach->name} diaktifkan kembali di Kenali Coach Kami."
                : "Foto {$coach->name} dinonaktifkan dari Kenali Coach Kami. Akun coach tetap aktif."
        );
    }

    /** @return array{total_active: int, visible: int, hidden: int} */
    #[Computed]
    public function summary(): array
    {
        $counts = User::query()
            ->where('role', 'pt')
            ->where('is_active', true)
            ->selectRaw('COUNT(*) as total_active')
            ->selectRaw('SUM(CASE WHEN show_in_member_coaches = 1 THEN 1 ELSE 0 END) as visible')
            ->selectRaw('SUM(CASE WHEN show_in_member_coaches = 0 THEN 1 ELSE 0 END) as hidden')
            ->first();

        return [
            'total_active' => (int) ($counts?->total_active ?? 0),
            'visible' => (int) ($counts?->visible ?? 0),
            'hidden' => (int) ($counts?->hidden ?? 0),
        ];
    }

    /** @return EloquentCollection<int, User> */
    #[Computed]
    public function coaches(): EloquentCollection
    {
        $search = trim($this->search);

        return User::query()
            ->where('role', 'pt')
            ->where('is_active', true)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $nested) use ($search): void {
                    $nested->where('name', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%');
                });
            })
            ->when($this->visibilityFilter === 'visible', fn (Builder $query): Builder => $query->where('show_in_member_coaches', true))
            ->when($this->visibilityFilter === 'hidden', fn (Builder $query): Builder => $query->where('show_in_member_coaches', false))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'photo', 'role', 'is_active', 'is_head_coach', 'show_in_member_coaches'])
            ->sortBy(fn (User $coach): int => $coach->memberCoachShowcasePriority())
            ->values();
    }

    private function authorizeManager(): void
    {
        $user = Auth::user();

        abort_unless($user instanceof User && ($user->role === 'admin' || $user->isHeadCoach()), 403);
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-heading">Foto Kenali Coach Kami</h1>
            <p class="mt-1 text-sm text-body">Atur foto coach aktif yang ditampilkan pada bagian <strong class="text-heading">Kenali Coach Kami</strong> di dashboard member tanpa menonaktifkan akun coach.</p>
        </div>
        <a href="{{ route('admin.akun.trainer.index') }}" wire:navigate
            class="inline-flex shrink-0 items-center justify-center rounded-lg border border-default-medium bg-neutral-secondary-medium px-4 py-2 text-sm font-medium text-heading hover:bg-neutral-tertiary-medium">
            Kelola Akun Trainer
        </a>
    </div>

    @if (session()->has('success'))
        <div role="status" class="rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800">
            {{ session('success') }}
        </div>
    @endif

    @php
        $summary = $this->summary;
    @endphp

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div class="rounded-xl border border-default bg-neutral-primary-soft p-4">
            <p class="text-xs font-medium uppercase tracking-wide text-body">Coach Aktif</p>
            <p class="mt-1 text-2xl font-bold text-heading tabular-nums">{{ $summary['total_active'] }}</p>
        </div>
        <div class="rounded-xl border border-green-200 bg-green-50 p-4">
            <p class="text-xs font-medium uppercase tracking-wide text-green-800">Tampil di Member</p>
            <p class="mt-1 text-2xl font-bold text-green-800 tabular-nums">{{ $summary['visible'] }}</p>
        </div>
        <div class="rounded-xl border border-red-200 bg-red-50 p-4">
            <p class="text-xs font-medium uppercase tracking-wide text-red-800">Foto Dinonaktifkan</p>
            <p class="mt-1 text-2xl font-bold text-red-800 tabular-nums">{{ $summary['hidden'] }}</p>
        </div>
    </div>

    <div class="flex flex-col gap-3 rounded-xl border border-default bg-neutral-primary-soft p-4 md:flex-row md:items-center md:justify-between">
        <div class="flex flex-wrap gap-2" role="group" aria-label="Filter status foto coach">
            @foreach (['all' => 'Semua', 'visible' => 'Tampil', 'hidden' => 'Nonaktif'] as $filterKey => $filterLabel)
                <button
                    type="button"
                    wire:key="visibility-filter-{{ $filterKey }}"
                    wire:click="setVisibilityFilter('{{ $filterKey }}')"
                    @class([
                        'cursor-pointer rounded-lg px-3.5 py-2 text-sm font-medium transition',
                        'bg-brand font-semibold text-[#0b0c0d]' => $visibilityFilter === $filterKey,
                        'border border-default-medium bg-neutral-secondary-medium text-heading hover:bg-neutral-tertiary-medium' => $visibilityFilter !== $filterKey,
                    ])
                >
                    {{ $filterLabel }}
                </button>
            @endforeach
        </div>

        <div class="relative w-full md:max-w-xs">
            <label for="coach-photo-search" class="sr-only">Cari nama atau email coach</label>
            <div class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3">
                <svg class="size-4 text-body" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                    <path stroke="currentColor" stroke-linecap="round" stroke-width="2" d="m21 21-3.5-3.5M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0Z"/>
                </svg>
            </div>
            <input
                id="coach-photo-search"
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="Cari nama atau email coach..."
                autocomplete="off"
                class="block w-full rounded-lg border border-default-medium bg-neutral-secondary-medium py-2 pe-3 ps-9 text-sm text-heading placeholder:text-body focus:border-brand focus:ring-brand"
            >
        </div>
    </div>

    <p class="text-xs text-body">
        Catatan: Daftar di bawah menampilkan coach dengan akun aktif. Coach dengan akun nonaktif otomatis tidak tampil di dashboard member.
    </p>

    <div
        class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
        wire:loading.class="opacity-60"
        wire:target="search,setVisibilityFilter"
    >
        @forelse ($this->coaches as $coach)
            <article
                wire:key="coach-photo-{{ $coach->id }}"
                data-testid="coach-photo-card-{{ $coach->id }}"
                @class([
                    'flex flex-col overflow-hidden rounded-2xl border bg-neutral-primary-soft transition',
                    'border-default' => $coach->show_in_member_coaches,
                    'border-red-200/70' => ! $coach->show_in_member_coaches,
                ])
            >
                <div class="relative aspect-[3/4] overflow-hidden bg-neutral-900">
                    @if ($coach->photo)
                        <img
                            src="{{ asset('storage/'.$coach->photo) }}"
                            alt="Foto {{ $coach->name }}"
                            loading="lazy"
                            @class([
                                'h-full w-full object-cover object-top transition',
                                'opacity-45 grayscale' => ! $coach->show_in_member_coaches,
                            ])
                        >
                    @else
                        <div
                            @class([
                                'flex h-full w-full flex-col items-center justify-center gap-2 px-4 text-center',
                                'opacity-50' => ! $coach->show_in_member_coaches,
                            ])
                        >
                            <span class="text-5xl font-extrabold text-brand">{{ mb_strtoupper(mb_substr($coach->name, 0, 1)) }}</span>
                            <span class="text-xs text-body">Belum ada foto (tampil inisial)</span>
                        </div>
                    @endif

                    <div class="absolute inset-x-3 top-3 flex items-center justify-between gap-2">
                        <span
                            @class([
                                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold shadow-xs',
                                'bg-green-100 text-green-800' => $coach->show_in_member_coaches,
                                'bg-red-100 text-red-800' => ! $coach->show_in_member_coaches,
                            ])
                        >
                            <span @class(['size-2 rounded-full', 'bg-green-500' => $coach->show_in_member_coaches, 'bg-red-500' => ! $coach->show_in_member_coaches]) aria-hidden="true"></span>
                            {{ $coach->show_in_member_coaches ? 'Tampil' : 'Nonaktif' }}
                        </span>

                        @if ($coach->isHeadCoach())
                            <span class="rounded-full bg-brand px-2.5 py-1 text-[11px] font-bold text-[#0b0c0d]">Head Coach</span>
                        @endif
                    </div>
                </div>

                <div class="flex flex-1 flex-col justify-between gap-4 p-4">
                    <div class="min-w-0">
                        <h2 class="truncate text-base font-semibold text-heading">{{ $coach->name }}</h2>
                        <p class="truncate text-xs text-body">{{ $coach->email }}</p>
                        <p class="mt-2 text-xs text-body">
                            Status akun: <span class="font-medium text-green-600">Aktif</span>
                        </p>
                    </div>

                    <div class="flex flex-col gap-2">
                        <button
                            type="button"
                            wire:click="togglePhotoVisibility({{ $coach->id }})"
                            wire:loading.attr="disabled"
                            wire:target="togglePhotoVisibility({{ $coach->id }})"
                            @class([
                                'inline-flex w-full cursor-pointer items-center justify-center rounded-lg px-3.5 py-2.5 text-sm font-semibold transition disabled:cursor-not-allowed disabled:opacity-50',
                                'border border-red-200 bg-red-50 text-red-700 hover:bg-red-100' => $coach->show_in_member_coaches,
                                'bg-brand text-[#0b0c0d] hover:bg-brand-strong' => ! $coach->show_in_member_coaches,
                            ])
                        >
                            <span wire:loading.remove wire:target="togglePhotoVisibility({{ $coach->id }})">
                                {{ $coach->show_in_member_coaches ? 'Nonaktifkan Foto' : 'Aktifkan Foto' }}
                            </span>
                            <span wire:loading wire:target="togglePhotoVisibility({{ $coach->id }})">Memproses...</span>
                        </button>

                        <a
                            href="{{ route('admin.akun.trainer.edit', $coach) }}"
                            wire:navigate
                            class="inline-flex w-full items-center justify-center rounded-lg border border-default-medium bg-neutral-secondary-medium px-3.5 py-2 text-xs font-medium text-heading hover:bg-neutral-tertiary-medium"
                        >
                            Edit Profil &amp; Foto
                        </a>
                    </div>
                </div>
            </article>
        @empty
            <div class="col-span-full rounded-2xl border border-default bg-neutral-primary-soft px-6 py-12 text-center">
                <p class="text-sm font-medium text-heading">Tidak ada coach yang ditemukan.</p>
                <p class="mt-1 text-xs text-body">
                    @if ($search !== '' || $visibilityFilter !== 'all')
                        Coba ubah kata kunci pencarian atau filter status foto.
                    @else
                        Belum ada akun coach aktif yang terdaftar.
                    @endif
                </p>
            </div>
        @endforelse
    </div>
</div>
