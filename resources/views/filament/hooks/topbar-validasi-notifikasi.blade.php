@php
    $user = auth()->user();
    if (! $user) {
        return;
    }

    $pendingCount = \App\Filament\Resources\ValidasiPerubahanResource::jumlahAntreanAktifUntuk($user);
    $unreadHasilCount = \App\Models\NotifikasiValidasi::jumlahBelumDibacaUntuk((int) $user->id);

    $badgeTotal = $user->isAdminRt()
        ? ($unreadHasilCount > 0 ? $unreadHasilCount : $pendingCount)
        : ($pendingCount + $unreadHasilCount);

    $urlNotifikasi = \App\Filament\Pages\Notifikasi::getUrl();
@endphp

<div class="flex items-center mr-1">
    <a
        href="{{ $urlNotifikasi }}"
        wire:navigate
        title="Buka Pusat Notifikasi"
        class="relative inline-flex items-center justify-center h-9 w-9 rounded-lg border border-[#e5ecf4] bg-white text-[#334155] hover:bg-[#f0f7ff] hover:border-primary-300 hover:text-primary-600 transition"
    >
        <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
        </svg>

        @if($badgeTotal > 0)
            <span class="absolute -top-1.5 -right-1.5 inline-flex items-center justify-center min-w-[1.15rem] h-[1.15rem] px-1 rounded-full bg-primary-600 text-white text-[10px] font-bold shadow-xs">
                {{ $badgeTotal > 99 ? '99+' : $badgeTotal }}
            </span>
        @endif
    </a>
</div>
