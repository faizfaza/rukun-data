<x-filament-panels::page class="fi-dashboard-page">
    <div class="rd-dash-stack">
        {{-- 1. Banner Utama + Kategori Ringkasan Kependudukan (4 KPI Prioritas) --}}
        @livewire(\App\Filament\Widgets\RingkasanWidget::class)

        {{-- 2. Kategori Demografi Penduduk --}}
        <section class="rd-dash-section">
            <h3 class="rd-dash-section-title">Demografi penduduk</h3>

            <div class="rd-dash-grid-2">
                @livewire(\App\Filament\Widgets\KelompokUmurChart::class)
                @livewire(\App\Filament\Widgets\JenisKelaminChart::class)
            </div>
        </section>

        {{-- 3. Kategori Sosial & Ekonomi --}}
        <section class="rd-dash-section">
            <h3 class="rd-dash-section-title">Sosial dan ekonomi</h3>

            <div class="rd-dash-grid-2">
                @livewire(\App\Filament\Widgets\PendidikanChart::class)
                @livewire(\App\Filament\Widgets\PekerjaanChart::class)
            </div>
        </section>

        {{-- 4. Kategori Sebaran Wilayah --}}
        @livewire(\App\Filament\Widgets\KeluargaPerRtChart::class)
    </div>
</x-filament-panels::page>
