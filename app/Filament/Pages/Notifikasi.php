<?php

namespace App\Filament\Pages;

use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\ValidasiPerubahanResource;
use App\Models\NotifikasiValidasi;
use App\Models\ValidasiPerubahan;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class Notifikasi extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'notifikasi';

    protected static ?string $title = 'Notifikasi';

    protected string $view = 'filament.pages.notifikasi';

    public string $tab = 'hasil';

    public function mount(): void
    {
        $user = auth()->user();
        if (! $user) {
            return;
        }

        $unreadCount = $this->getUnreadHasilCount();
        $pendingCount = $this->getPendingAntreanCount();

        if ($unreadCount > 0 || $user->isAdminRt()) {
            $this->tab = 'hasil';
        } elseif ($pendingCount > 0) {
            $this->tab = 'antrean';
        } else {
            $this->tab = 'hasil';
        }
    }

    public function getSubheading(): ?string
    {
        $belumDibaca = $this->getUnreadHasilCount();
        $antrean = $this->getPendingAntreanCount();

        return ($belumDibaca > 0 ? "{$belumDibaca} belum dibaca, " : '')
            .($antrean > 0 ? "{$antrean} antrean menunggu proses" : ($belumDibaca > 0 ? 'tidak ada antrean' : 'Tidak ada antrean'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('bukaValidasi')
                ->label('Buka Validasi')
                ->url(ValidasiPerubahanResource::getUrl('index')),
            Action::make('tandaiSemua')
                ->label('Tandai semua dibaca')
                ->color('gray')
                ->visible(fn (): bool => $this->getUnreadHasilCount() > 0)
                ->action(fn () => $this->tandaiSemuaDibaca()),
        ];
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['hasil', 'antrean', 'log_kk'], true)) {
            $this->tab = $tab;
        }
    }

    public function tandaiSemuaDibaca(): void
    {
        if (! Schema::hasTable('notifikasi_validasi')) {
            return;
        }

        NotifikasiValidasi::query()
            ->where('id_pengguna', auth()->id())
            ->whereNull('dibaca_pada')
            ->update(['dibaca_pada' => now()]);

        NotifikasiValidasi::flushUnreadMemo();

        Notification::make()
            ->title('Semua notifikasi telah ditandai sudah dibaca')
            ->success()
            ->send();
    }

    public function getUnreadHasilCount(): int
    {
        return NotifikasiValidasi::jumlahBelumDibacaUntuk((int) auth()->id());
    }

    public function getPendingAntreanCount(): int
    {
        return ValidasiPerubahanResource::jumlahAntreanAktifUntuk(auth()->user());
    }

    public function getLogPerubahanKkCount(): int
    {
        return AuditLogResource::getEloquentQuery()
            ->whereIn('nama_tabel', ['keluarga', 'anggota', 'aset_keluarga', 'ekonomi_keluarga'])
            ->count();
    }

    /**
     * @return Collection<int, NotifikasiValidasi>
     */
    public function getHasilNotifList(): Collection
    {
        if (! Schema::hasTable('notifikasi_validasi')) {
            return collect();
        }

        return NotifikasiValidasi::query()
            ->where('id_pengguna', auth()->id())
            ->latest('id')
            ->limit(30)
            ->get();
    }

    /**
     * @return Collection<int, ValidasiPerubahan>
     */
    public function getAntreanList(): Collection
    {
        if (! Schema::hasTable('validasi_perubahan')) {
            return collect();
        }

        return ValidasiPerubahanResource::getEloquentQuery()
            ->limit(25)
            ->get();
    }

    /**
     * @return Collection<int, \App\Models\AuditLog>
     */
    public function getLogPerubahanKk(): Collection
    {
        return AuditLogResource::getEloquentQuery()
            ->whereIn('nama_tabel', ['keluarga', 'anggota', 'aset_keluarga', 'ekonomi_keluarga'])
            ->limit(20)
            ->get();
    }
}
