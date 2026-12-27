<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ValidasiPerubahanResource\Pages;
use App\Models\ValidasiPerubahan;
use App\Support\AuditFormatter;
use App\Support\WilayahAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class ValidasiPerubahanResource extends Resource
{
    protected static ?string $model = ValidasiPerubahan::class;

    protected static ?string $slug = 'validasi-perubahan';

    protected static ?string $navigationLabel = 'Validasi';

    protected static ?string $modelLabel = 'Validasi Perubahan';

    protected static ?string $pluralModelLabel = 'Validasi';

    protected static string|\UnitEnum|null $navigationGroup = 'Pendataan';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?int $navigationSort = 2;

    /** @var array<string, int> */
    private static array $pendingBadgeMemo = [];

    private static ?bool $tabelValidasiAda = null;

    public static function jumlahAntreanAktifUntuk(?\App\Models\User $user): int
    {
        if (! $user) {
            return 0;
        }

        if (self::$tabelValidasiAda === null) {
            try {
                self::$tabelValidasiAda = Schema::hasTable('validasi_perubahan');
            } catch (\Throwable) {
                self::$tabelValidasiAda = false;
            }
        }

        if (! self::$tabelValidasiAda) {
            return 0;
        }

        $key = $user->id.':'.($user->role?->value ?? '').':'.($user->id_wilayah ?? 'all');
        if (isset(self::$pendingBadgeMemo[$key])) {
            return self::$pendingBadgeMemo[$key];
        }

        $query = static::getEloquentQuery();

        if ($user->isAdminRw()) {
            $count = (clone $query)->where('status', ValidasiPerubahan::STATUS_MENUNGGU_RW)->count();
        } elseif ($user->isAdminDesa() || $user->isSuperadmin() || $user->isAdmin()) {
            $count = (clone $query)->where('status', ValidasiPerubahan::STATUS_MENUNGGU_DESA)->count();
        } else {
            $count = (clone $query)->whereIn('status', [
                ValidasiPerubahan::STATUS_MENUNGGU_RW,
                ValidasiPerubahan::STATUS_MENUNGGU_DESA,
            ])->count();
        }

        return self::$pendingBadgeMemo[$key] = $count;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::jumlahAntreanAktifUntuk(auth()->user());

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'primary';
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with(['pengaju', 'wilayahRt', 'wilayahRw', 'wilayahDesa', 'wilayahTujuan', 'verifikatorRw', 'verifikatorDesa'])
            ->latest('created_at');

        $user = auth()->user();
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperadmin() || $user->isAdmin()) {
            return $query;
        }

        if ($user->isAdminDesa()) {
            $allowedRtIds = WilayahAccess::allowedRtIds($user) ?? [];

            return $query->where(function (Builder $q) use ($user, $allowedRtIds): void {
                $q->where('id_wilayah_desa', $user->id_wilayah);
                if ($allowedRtIds !== []) {
                    $q->orWhereIn('id_wilayah_rt', $allowedRtIds);
                }
            });
        }

        if ($user->isAdminRw()) {
            $allowedRtIds = WilayahAccess::allowedRtIds($user) ?? [];

            return $query->where(function (Builder $q) use ($user, $allowedRtIds): void {
                $q->where('id_wilayah_rw', $user->id_wilayah)
                    ->orWhere('id_pengguna', $user->id);
                if ($allowedRtIds !== []) {
                    $q->orWhereIn('id_wilayah_rt', $allowedRtIds);
                }
            });
        }

        if ($user->isAdminRt()) {
            return $query->where(function (Builder $q) use ($user): void {
                $q->where('id_pengguna', $user->id);
                if ($user->id_wilayah) {
                    $q->orWhere('id_wilayah_rt', $user->id_wilayah);
                }
            });
        }

        return $query->where('id_pengguna', $user->id);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordAction('lihatRincian')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu Pengajuan')
                    ->dateTime('d M Y H.i')
                    ->sortable(),

                TextColumn::make('pengaju.name')
                    ->label('Pengaju')
                    ->default('Petugas')
                    ->description(fn (ValidasiPerubahan $record): string => trim(
                        ($record->pengaju?->role?->label() ?? $record->peran_pengaju ?? '')
                        .($record->wilayahRt ? ' · '.$record->wilayahRt->nama : '')
                        .($record->wilayahRw ? ' ('.$record->wilayahRw->nama.')' : '')
                    ))
                    ->searchable(),

                TextColumn::make('aksi')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ValidasiPerubahan::labelAksi($state))
                    ->color(fn (string $state): string => match ($state) {
                        'pindah' => 'warning',
                        'created' => 'success',
                        'updated' => 'info',
                        'deleted' => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('nama_tabel')
                    ->label('Data KK Terkait')
                    ->weight('bold')
                    ->formatStateUsing(fn (ValidasiPerubahan $record): string => $record->labelKeluargaTerkait())
                    ->description(fn (ValidasiPerubahan $record): string => AuditFormatter::labelTabel($record->nama_tabel)
                        .($record->wilayahRt ? ' · '.$record->wilayahRt->nama : '')
                        .($record->wilayahRw ? ' / '.$record->wilayahRw->nama : '')
                    ),

                TextColumn::make('ringkasan')
                    ->label('Rincian perubahan')
                    ->wrap()
                    ->searchable()
                    ->description(fn (ValidasiPerubahan $record): ?string => $record->catatan_pengaju
                        ? 'Catatan pengaju: '.$record->catatan_pengaju
                        : null
                    ),

                TextColumn::make('status')
                    ->label('Status Validasi')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ValidasiPerubahan::labelStatus($state))
                    ->color(fn (string $state): string => ValidasiPerubahan::warnaStatus($state))
                    ->description(function (ValidasiPerubahan $record): ?string {
                        if ($record->status === ValidasiPerubahan::STATUS_MENUNGGU_DESA && $record->verifikatorRw) {
                            return 'RW: Disetujui oleh '.$record->verifikatorRw->name;
                        }
                        if ($record->status === ValidasiPerubahan::STATUS_DISETUJUI && $record->verifikatorDesa) {
                            return 'Desa: Disahkan oleh '.$record->verifikatorDesa->name;
                        }
                        if ($record->status === ValidasiPerubahan::STATUS_DITOLAK) {
                            return 'Alasan: '.($record->catatan_desa ?: $record->catatan_rw ?: 'Ditolak');
                        }

                        return null;
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->striped()
            ->stackedOnMobile()
            ->filters([
                SelectFilter::make('status')
                    ->label('Status Validasi')
                    ->options([
                        ValidasiPerubahan::STATUS_MENUNGGU_RW => 'Menunggu Verifikasi RW',
                        ValidasiPerubahan::STATUS_MENUNGGU_DESA => 'Menunggu Verifikasi Desa',
                        ValidasiPerubahan::STATUS_DISETUJUI => 'Disetujui (Terverifikasi Desa)',
                        ValidasiPerubahan::STATUS_DITOLAK => 'Ditolak (Dikembalikan)',
                        ValidasiPerubahan::STATUS_DIBATALKAN => 'Dibatalkan pengaju',
                    ]),
                SelectFilter::make('aksi')
                    ->label('Jenis Pengajuan')
                    ->options([
                        'pindah' => 'Mutasi / Pindah',
                        'created' => 'Penambahan Data',
                        'updated' => 'Perubahan Data',
                        'deleted' => 'Penghapusan / Arsip',
                    ]),
            ])
            ->actions([
                Action::make('setujuiRw')
                    ->label('Setujui dan teruskan ke desa')
                    ->icon('heroicon-m-arrow-right-circle')
                    ->color('success')
                    ->button()
                    ->size('sm')
                    ->visible(fn (ValidasiPerubahan $record): bool => auth()->user() ? $record->bolehDiverifikasiRwOleh(auth()->user()) && auth()->user()->isAdminRw() : false)
                    ->form([
                        Textarea::make('catatan_rw')
                            ->label('Catatan Verifikasi RW (Opsional)')
                            ->placeholder('Misal: Data warga pindah sudah sesuai surat pengantar RT.')
                            ->rows(2),
                    ])
                    ->modalHeading('Setujui dan teruskan ke Admin Desa')
                    ->modalDescription('Pengajuan ini akan ditandai telah diverifikasi oleh RW dan diteruskan ke tingkat Desa untuk pengesahan akhir.')
                    ->modalSubmitActionLabel('Setujui')
                    ->action(function (ValidasiPerubahan $record, array $data): void {
                        $user = auth()->user();
                        abort_unless($user && $record->bolehDiverifikasiRwOleh($user), 403);

                        $record->setujuiOlehRw($user, $data['catatan_rw'] ?? null);

                        Notification::make()
                            ->title('Disetujui RW dan diteruskan ke desa')
                            ->body('Pengajuan kini menunggu pengesahan akhir dari Admin Desa / Kepala Desa.')
                            ->success()
                            ->send();
                    }),

                Action::make('setujuiDesa')
                    ->label('Setujui dan sahkan')
                    ->icon('heroicon-m-check-badge')
                    ->color('success')
                    ->button()
                    ->size('sm')
                    ->visible(fn (ValidasiPerubahan $record): bool => auth()->user() ? $record->bolehDiverifikasiDesaOleh(auth()->user()) : false)
                    ->form([
                        Textarea::make('catatan_desa')
                            ->label('Catatan Pengesahan Desa (Opsional)')
                            ->placeholder('Misal: Disetujui oleh Pemerintah Desa.')
                            ->rows(2),
                    ])
                    ->modalHeading('Pengesahan Akhir Tingkat Desa')
                    ->modalDescription('Menyetujui pengajuan ini akan mengesahkan validitas data pada tingkat Pemerintah Desa.')
                    ->modalSubmitActionLabel('Sahkan Perubahan Data')
                    ->action(function (ValidasiPerubahan $record, array $data): void {
                        $user = auth()->user();
                        abort_unless($user && $record->bolehDiverifikasiDesaOleh($user), 403);

                        try {
                            $record->setujuiOlehDesa($user, $data['catatan_desa'] ?? null);
                        } catch (\LogicException $e) {
                            Notification::make()->title('Belum bisa disahkan')->body($e->getMessage())->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()
                            ->title('Data Resmi Disahkan Desa')
                            ->body('Pengajuan perubahan/mutasi warga telah terverifikasi penuh.')
                            ->success()
                            ->send();
                    }),

                Action::make('tolak')
                    ->label('Tolak')
                    ->icon('heroicon-m-x-circle')
                    ->color('danger')
                    ->button()
                    ->size('sm')
                    ->visible(fn (ValidasiPerubahan $record): bool => auth()->user() ? $record->bolehDitolakOleh(auth()->user()) : false)
                    ->form([
                        Textarea::make('alasan')
                            ->label('Alasan Penolakan')
                            ->required()
                            ->placeholder('Jelaskan alasan penolakan agar petugas pengaju dapat memperbaikinya.')
                            ->rows(3),
                    ])
                    ->modalHeading('Tolak pengajuan')
                    ->modalDescription('Menolak pengajuan ini akan membatalkan perubahan dan mengembalikan data ke kondisi sebelum diajukan.')
                    ->modalSubmitActionLabel('Tolak')
                    ->action(function (ValidasiPerubahan $record, array $data): void {
                        $user = auth()->user();
                        abort_unless($user && $record->bolehDitolakOleh($user), 403);

                        $record->tolak($user, (string) $data['alasan']);

                        Notification::make()
                            ->title('Pengajuan ditolak, data dikembalikan')
                            ->body('Perubahan telah dibatalkan dan dikembalikan ke versi sebelumnya.')
                            ->warning()
                            ->send();
                    }),

                Action::make('batalkan')
                    ->label('Batalkan')
                    ->icon('heroicon-m-arrow-uturn-left')
                    ->color('gray')
                    ->button()
                    ->size('sm')
                    ->visible(fn (ValidasiPerubahan $record): bool => auth()->user() ? $record->bolehDibatalkanOleh(auth()->user()) : false)
                    ->requiresConfirmation()
                    ->modalHeading('Batalkan pengajuan ini?')
                    ->modalDescription('Pengajuan ditarik dari antrean dan data resmi tidak berubah. Anda bisa mengajukan lagi kapan saja.')
                    ->modalSubmitActionLabel('Batalkan pengajuan')
                    ->modalCancelActionLabel('Kembali')
                    ->action(function (ValidasiPerubahan $record): void {
                        $record->refresh()->batalkan(auth()->user());
                        Notification::make()->title('Pengajuan dibatalkan')->success()->send();
                    }),

                Action::make('perbaiki')
                    ->label('Perbaiki dan ajukan ulang')
                    ->icon('heroicon-m-pencil-square')
                    ->color('primary')
                    ->button()
                    ->size('sm')
                    ->visible(fn (ValidasiPerubahan $record): bool => auth()->user() ? $record->bolehDiperbaikiOleh(auth()->user()) : false)
                    ->url(fn (ValidasiPerubahan $record): string => KeluargaResource::getUrl('create', ['perbaiki' => $record->id])),

                Action::make('lihatRincian')
                    ->label('Rincian')
                    ->icon('heroicon-m-eye')
                    ->color('gray')
                    ->modalHeading('Rincian validasi')
                    ->modalWidth('4xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->modalContent(fn (ValidasiPerubahan $record): View => view('filament.modals.validasi-perubahan-detail', [
                        'record' => $record,
                    ])),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListValidasiPerubahans::route('/'),
        ];
    }
}

