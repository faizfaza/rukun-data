@php
    $user = auth()->user();
    $desa = $user?->desaWilayah();
    if (! $desa && ($user?->isSuperadmin() || $user?->isAdmin())) {
        $reqDesaId = request()->integer('desa');
        $aktifIds = \App\Models\Wilayah::idDesaKlienAktif();
        if ($reqDesaId && in_array($reqDesaId, $aktifIds, true)) {
            $desa = \App\Models\Wilayah::where('level', 'desa')->find($reqDesaId);
        }
        $desa ??= \App\Models\Wilayah::desaKlienDefault();
    }

    $pengaturan = $desa ? $desa->pengaturanDesa() : \App\Models\Wilayah::DEFAULT_PENGATURAN_DESA;
    $namaDesa = filled($pengaturan['nama_tampilan'] ?? null)
        ? $pengaturan['nama_tampilan']
        : ($desa?->nama ?? 'Belum Ada Desa');
    $sloganDesa = $pengaturan['slogan'] ?: 'Sistem Informasi Kependudukan Desa';

    $bisaAturDesa = (bool) ($user?->isSuperadmin() || $user?->isAdmin() || $user?->isAdminDesa());
    $urlPengaturan = $bisaAturDesa
        ? \App\Filament\Pages\PengaturanDesa::getUrl(array_filter(['desa' => $desa?->id]))
        : null;
@endphp

@if($user)
    <div class="mx-3 mt-1 mb-3 rounded-lg border border-[var(--rd-line)] bg-white p-3">
        <div class="flex items-start justify-between gap-2">
            <div class="text-sm font-semibold text-[#0f2643] leading-snug break-words">
                {{ $namaDesa }}
            </div>

            @if($urlPengaturan)
                <a
                    href="{{ $urlPengaturan }}"
                    wire:navigate
                    title="Pengaturan Desa"
                    class="shrink-0 text-xs font-semibold leading-5 text-primary-600 hover:underline"
                >
                    Atur
                </a>
            @endif
        </div>

        <div class="mt-0.5 text-xs text-[#475569] leading-relaxed break-words">
            {{ $sloganDesa }}
        </div>

        @if($desa && filled($pengaturan['nama_kepala_desa'] ?? null))
            <div class="mt-2 pt-2 border-t border-[#e2edf9] text-xs font-medium text-[#334155] leading-snug break-words">
                <span class="text-[#64748b] font-normal">Kepala Desa:</span> {{ $pengaturan['nama_kepala_desa'] }}
            </div>
        @endif
    </div>
@endif
