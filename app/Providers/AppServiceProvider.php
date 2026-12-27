<?php

namespace App\Providers;

use App\Models\Anggota;
use App\Models\AsetKeluarga;
use App\Models\AuditLog;
use App\Models\EkonomiKeluarga;
use App\Models\Keluarga;
use App\Models\User;
use App\Models\Wilayah;
use App\Observers\AuditObserver;
use App\Observers\WilayahObserver;
use App\Support\OperationalGuard;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Events\ServingFilament;
use Filament\Support\Facades\FilamentColor;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Aturan hierarki wilayah ditegakkan di model (seeder/console/filament).
        Wilayah::observe(WilayahObserver::class);
        foreach ([Keluarga::class, Anggota::class, User::class] as $model) {
            $model::observe(OperationalGuard::class);
        }

        Keluarga::observe(AuditObserver::class);
        Anggota::observe(AuditObserver::class);
        EkonomiKeluarga::observe(AuditObserver::class);
        AsetKeluarga::observe(AuditObserver::class);

        // Fase 2.8: audit juga mencatat wilayah dan akun (buat/ubah/nonaktifkan),
        // tetap tanpa menyimpan nilai sensitif (password tidak pernah dicatat).
        Wilayah::observe(AuditObserver::class);
        User::observe(AuditObserver::class);

        // Notulensi: di HP aplikasi hanya untuk melihat. Tombol pengubah data
        // diberi penanda, lalu disembunyikan lewat theme.css.
        foreach ([CreateAction::class, EditAction::class, DeleteAction::class, RestoreAction::class, DeleteBulkAction::class] as $aksi) {
            $aksi::configureUsing(fn (Action $action) => $action->extraAttributes(['class' => 'rd-desktop-saja'], merge: true));
        }

        // DESIGN.md §7.2: tombol filter dan kolom selalu memakai teks.
        Table::configureUsing(fn (Table $table): Table => $table
            ->filtersTriggerAction(fn (Action $action): Action => $action->button()->label('Filter')->color('gray')
                ->extraAttributes(['class' => $table->getActiveFiltersCount() ? '' : 'rd-tanpa-angka'], merge: true))
            ->columnManagerTriggerAction(fn (Action $action): Action => $action->button()->label('Kolom')->color('gray')));

        Event::listen(ServingFilament::class, function (): void {
            $user = auth()->user();
            $desa = $user?->desaWilayah();
            if (! $desa && ($user?->isSuperadmin() || $user?->isAdmin())) {
                try {
                    $desa = Wilayah::desaKlienDefault();
                } catch (\Throwable) {
                    $desa = null;
                }
            }
            if ($desa) {
                $warna = (string) $desa->pengaturanDesa('warna_tema', Wilayah::WARNA_TEMA_BAWAAN);
                FilamentColor::register([
                    'primary' => Wilayah::ronaTema($warna),
                ]);
            }
        });

        Event::listen(Login::class, function (Login $event): void {
            if ($event->user) {
                $userId = $event->user->getAuthIdentifier();
                AuditLog::create([
                    'id_pengguna' => $userId,
                    'aksi' => 'login',
                    'nama_tabel' => 'users',
                    'id_record' => (int) $userId,
                ]);
            }
        });
    }
}
