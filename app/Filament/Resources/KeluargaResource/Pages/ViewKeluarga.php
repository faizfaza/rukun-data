<?php

namespace App\Filament\Resources\KeluargaResource\Pages;

use App\Filament\Concerns\MenampilkanPengajuan;
use App\Filament\Pages\KonfirmasiPengajuan;
use App\Filament\Resources\KeluargaResource;
use App\Filament\Schemas\Profil;
use App\Models\Anggota;
use App\Models\Keluarga;
use App\Models\RefHubungan;
use App\Models\ValidasiPerubahan;
use App\Models\Wilayah;
use App\Observers\AuditObserver;
use App\Support\AturanKeluarga;
use App\Support\AuditFormatter;
use App\Support\MutasiWarga;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// PRD F5/§7.5: dekripsi penuh hanya di halaman detail untuk peran berhak.
class ViewKeluarga extends ViewRecord
{
    use MenampilkanPengajuan;

    protected static string $resource = KeluargaResource::class;

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Data Keluarga')
                // DESIGN.md §7.4: keterangan privasi pada data yang tampil penuh.
                ->description('Data pribadi, jangan dibagikan di luar keperluan pendataan.')
                ->schema([
                    // Keputusan 5/2.4: admin_rw (saat rw_lihat_penuh=false) melihat
                    // No KK tersamarkan; superadmin & admin_rt melihat penuh.
                    TextEntry::make('no_kk')
                        ->label('No KK')
                        ->icon(fn (): ?string => auth()->user()?->bolehLihatDataPenuh() ? null : 'heroicon-m-lock-closed')
                        ->formatStateUsing(fn (?string $state, Keluarga $record): ?string => auth()->user()?->bolehLihatDataPenuh()
                            ? $state
                            : $record->no_kk_masked),
                    TextEntry::make('wilayah.nama')
                        ->label('Wilayah')
                        ->formatStateUsing(fn (?string $state, Keluarga $record): string => $record->wilayah
                            ? $record->wilayah->alamatLengkap()
                            : 'Belum diisi'
                        ),
                    TextEntry::make('is_locked')
                        ->label('Status Data')
                        ->badge()
                        ->color(fn (Keluarga $record): string => $record->isLocked() ? 'danger' : 'success')
                        ->formatStateUsing(fn (Keluarga $record): string => $record->isLocked() ? 'Terkunci (Hanya Superadmin)' : 'Terbuka'),
                    TextEntry::make('alamat')->label('Alamat Domisili'),
                    TextEntry::make('alamat_ktp')
                        ->label('Alamat KTP')
                        ->formatStateUsing(fn (?string $state, Keluarga $record): string => $record->alamat_ktp ?: ($record->alamat ?: 'Belum diisi')),
                    TextEntry::make('kode_pos')->label('Kode pos'),
                ])->columns(3)->columnSpanFull(),

            Section::make('Anggota')
                ->description('Untuk menghapus satu anggota, buka Ubah lalu gunakan ikon tempat sampah pada kartu anggota, kemudian Simpan keluarga.')
                ->schema([
                    RepeatableEntry::make('anggota')
                        ->hiddenLabel()
                        ->schema([
                            Section::make(fn (Anggota $record): string => $record->nama_lengkap ?: 'Anggota')
                                ->description(fn (Anggota $record): string => collect([
                                    $record->hubungan?->nama,
                                    ['L' => 'Laki-laki', 'P' => 'Perempuan'][$record->jenis_kelamin] ?? null,
                                    ['pindah' => 'Pindah', 'meninggal' => 'Meninggal'][$record->status_kependudukan] ?? null,
                                ])->filter()->implode(' · '))
                                ->schema([
                                    TextEntry::make('nik')
                                        ->label('NIK')
                                        ->icon(fn (): ?string => auth()->user()?->bolehLihatDataPenuh() ? null : 'heroicon-m-lock-closed')
                                        ->formatStateUsing(fn (?string $state, Anggota $record): ?string => auth()->user()?->bolehLihatDataPenuh()
                                            ? $state
                                            : $record->nik_masked),
                                    TextEntry::make('nama_lengkap')->label('Nama'),
                                    TextEntry::make('status_kependudukan')
                                        ->label('Status')
                                        ->badge()
                                        ->color(fn (?string $state): string => match ($state) {
                                            'pindah' => 'warning',
                                            'meninggal' => 'danger',
                                            default => 'success',
                                        })
                                        ->formatStateUsing(fn (?string $state): string => match ($state) {
                                            'pindah' => 'Pindah',
                                            'meninggal' => 'Meninggal',
                                            default => 'Menetap (Aktif)',
                                        }),
                                    TextEntry::make('hubungan.nama')->label('Hubungan'),
                                    TextEntry::make('jenis_kelamin')->label('L/P'),
                                    TextEntry::make('tanggal_lahir')->label('Lahir')->date('d M Y'),
                                    TextEntry::make('pendidikan.nama')->label('Pendidikan'),
                                    TextEntry::make('pekerjaan.nama')->label('Pekerjaan'),
                                    ...Profil::detail(),
                                ])
                                ->columns(4)
                                ->collapsible()
                                ->collapsed(fn (Anggota $record): bool => ! $this->record->anggota->first()?->is($record))
                                ->columnSpanFull(),
                        ])
                        ->extraAttributes(['class' => 'rd-daftar-anggota']),
                ])->columnSpanFull(),

            Section::make('Anggota yang Diarsipkan')
                ->description('Anggota yang pernah dihapus dari KK ini (misal pecah KK, cerai, atau pindah KK). Bisa dipulihkan lewat menu Lainnya di kanan atas, pilih Pulihkan Anggota Terhapus.')
                ->schema([
                    RepeatableEntry::make('anggotaTrashed')
                        ->hiddenLabel()
                        ->schema([
                            TextEntry::make('nik')
                                ->label('NIK')
                                ->icon(fn (): ?string => auth()->user()?->bolehLihatDataPenuh() ? null : 'heroicon-m-lock-closed')
                                ->formatStateUsing(fn (?string $state, Anggota $record): ?string => auth()->user()?->bolehLihatDataPenuh()
                                    ? $state
                                    : $record->nik_masked),
                            TextEntry::make('nama_lengkap')->label('Nama'),
                            TextEntry::make('hubungan.nama')->label('Hubungan Terakhir'),
                            TextEntry::make('status_kawin')
                                ->label('Status Kawin')
                                ->formatStateUsing(fn (?string $state): string => match ($state) {
                                    'belum_kawin' => 'Belum kawin',
                                    'kawin' => 'Kawin',
                                    'cerai_hidup' => 'Cerai hidup',
                                    'cerai_mati' => 'Cerai mati',
                                    default => $state ?? 'Belum diisi',
                                }),
                            TextEntry::make('deleted_at')
                                ->label('Diarsipkan Pada')
                                ->badge()
                                ->color('warning')
                                ->dateTime('d M Y H.i'),
                        ])
                        ->columns(5),
                ])
                ->collapsible()
                ->columnSpanFull()
                ->visible(fn (Keluarga $record): bool => $record->anggota()->onlyTrashed()->exists()),

            Section::make('Ekonomi dan Aset')->schema([
                RepeatableEntry::make('ekonomi')
                    ->hiddenLabel()
                    ->extraAttributes(['class' => 'rd-tanpa-judul'])
                    ->placeholder('Belum ada data ekonomi.')
                    ->schema([
                        TextEntry::make('tahun_data')->label('Tahun'),
                        TextEntry::make('kategori_ekonomi')->label('Kategori'),
                    ])
                    ->columns(2),
                RepeatableEntry::make('aset')
                    ->label('Aset')
                    ->extraAttributes(['class' => 'rd-tanpa-judul'])
                    ->placeholder('Belum ada data aset.')
                    ->schema([
                        TextEntry::make('jenis_aset')->label('Jenis aset'),
                        TextEntry::make('keterangan')->label('Keterangan')->placeholder('Belum diisi'),
                    ])
                    ->columns(2),
            ])->columns(1)->collapsible()->columnSpanFull(),

            Section::make('Riwayat Perubahan')
                ->schema([
                    ViewEntry::make('riwayat_aktivitas')
                        ->hiddenLabel()
                        ->view('filament.infolists.keluarga-activity-log'),
                ])
                ->collapsible()
                ->columnSpanFull(),
        ])
            ->columns(1);
    }

    /** @return \Illuminate\Support\Collection<int, Anggota> */
    private function arsipAnggota(): \Illuminate\Support\Collection
    {
        return $this->record->anggota()->onlyTrashed()->get()->reject(fn (Anggota $a): bool => $a->pengajuanGagal())->values();
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->disabled(fn (): bool => $this->record->isLocked() && ! (bool) auth()->user()?->isSuperadmin()),
            Action::make('cetak')
                ->label('Cetak Kartu Keluarga')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->url(fn (): string => route('keluarga.cetak', $this->record))
                ->openUrlInNewTab(),
            ActionGroup::make([
                Action::make('ajukan_pindah')
                    ->label('Ajukan Pindah')
                    ->icon('heroicon-o-truck')
                    ->color('gray')
                    ->modalSubmitAction(fn (Action $action): Action => $action->color('primary'))
                    ->visible(fn (): bool => ! $this->record->isLocked() || (bool) auth()->user()?->isSuperadmin() || (bool) auth()->user()?->isAdminDesa())
                    ->modalHeading('Ajukan Pindah')
                    ->modalDescription('Pengajuan dari Admin RT akan dikirim ke Admin RW lalu ke Admin Desa / Kepala Desa untuk disahkan.')
                    ->modalSubmitActionLabel('Kirim Pengajuan Pindah')
                    ->form([
                        Select::make('jenis_mutasi')
                            ->label('Cakupan Kepindahan')
                            ->options([
                                'keluarga' => 'Pindah Satu Keluarga (Seluruh Anggota KK)',
                                'anggota' => 'Pindah Anggota Keluarga Tertentu',
                            ])
                            ->default('keluarga')
                            ->required()
                            ->live(),

                        Select::make('id_anggota')
                            ->label('Pilih Anggota yang Pindah')
                            ->options(fn (): array => $this->record->anggota()->menetap()
                                ->get()
                                ->mapWithKeys(fn (Anggota $a): array => [$a->id => "{$a->nama_lengkap} ({$a->nik_masked})"])
                                ->all()
                            )
                            ->live()
                            ->visible(fn (Get $get): bool => $get('jenis_mutasi') === 'anggota')
                            ->required(fn (Get $get): bool => $get('jenis_mutasi') === 'anggota'),

                        Select::make('tipe_tujuan')
                            ->label('Tujuan Kepindahan')
                            ->options([
                                'keluar_desa' => 'Pindah Keluar Desa / Kelurahan',
                                'dalam_desa' => 'Pindah Antar RT / RW di Dalam Desa',
                            ])
                            ->default('keluar_desa')
                            ->required()
                            ->live(),

                        Select::make('id_wilayah_tujuan')
                            ->label('Pilih RT Tujuan di Desa Ini')
                            ->options(function (): array {
                                $desa = $this->record->wilayah?->desaInduk();
                                $query = Wilayah::operasional()->where('level', 'rt');
                                if ($desa) {
                                    $query->where('path', 'like', $desa->path.'%');
                                }

                                return $query->orderBy('path')
                                    ->get()
                                    ->mapWithKeys(fn (Wilayah $w): array => [$w->id => $w->alamatLengkap()])
                                    ->all();
                            })
                            ->searchable()
                            ->preload()
                            ->visible(fn (Get $get): bool => $get('tipe_tujuan') === 'dalam_desa')
                            ->required(fn (Get $get): bool => $get('tipe_tujuan') === 'dalam_desa'),

                        Select::make('cara_kk')
                            ->label('Keluarga di RT tujuan')
                            ->options([
                                'ada' => 'Masuk ke keluarga yang sudah ada',
                                'baru' => 'Buat keluarga baru, orang ini menjadi kepala keluarga',
                            ])
                            ->live()
                            ->visible($antarRt = fn (Get $get): bool => $get('jenis_mutasi') === 'anggota' && $get('tipe_tujuan') === 'dalam_desa')
                            ->required($antarRt),

                        TextInput::make('no_kk_tujuan')
                            ->label(fn (Get $get): string => $get('cara_kk') === 'baru' ? 'No KK baru' : 'No KK tujuan')
                            ->placeholder('16 digit angka No KK')
                            ->helperText('Lihat di KK atau surat pindahnya.')
                            ->rule('regex:/^[0-9]{16}$/')
                            ->validationMessages(['regex' => 'No KK harus tepat 16 digit angka.'])
                            ->extraInputAttributes(['inputmode' => 'numeric', 'maxlength' => '16', 'oninput' => "this.value = this.value.replace(/[^0-9]/g, '').slice(0, 16)"])
                            ->visible($pilihKk = fn (Get $get): bool => $antarRt($get) && filled($get('cara_kk')))
                            ->required($pilihKk),

                        Select::make('id_hubungan_tujuan')
                            ->label('Hubungan di keluarga tujuan')
                            ->options(fn (Get $get): array => AturanKeluarga::pilihan('id_hubungan', RefHubungan::whereKeyNot(RefHubungan::KEPALA)->orderBy('id')->pluck('nama', 'id')->all(), $this->record->anggota()->find($get('id_anggota'))?->only(['tanggal_lahir', 'jenis_kelamin']) ?? [], null))
                            ->helperText('Istri dan Menantu otomatis berstatus Kawin.')
                            ->visible($masukKk = fn (Get $get): bool => $antarRt($get) && $get('cara_kk') === 'ada')
                            ->required($masukKk),

                        Select::make('id_kepala_pengganti')
                            ->label('Kepala keluarga pengganti')
                            ->options(fn (Get $get): array => MutasiWarga::calonKepala($this->record, (int) $get('id_anggota')))
                            ->helperText('Yang pindah adalah Kepala Keluarga, jadi keluarga yang ditinggalkan perlu kepala baru.')
                            ->visible($kepalaPindah = fn (Get $get): bool => $get('jenis_mutasi') === 'anggota'
                                && (int) $get('id_anggota') === (int) $this->record->kepala?->id
                                && MutasiWarga::calonKepala($this->record, (int) $get('id_anggota')) !== [])
                            ->required($kepalaPindah),

                        Textarea::make('alamat_tujuan')
                            ->label('Alamat Tujuan Baru')
                            ->placeholder('Contoh: Jl. Melati No. 12, RT 03 / RW 02')
                            ->rows(2)
                            // Masuk KK yang sudah ada: alamatnya mengikuti KK itu.
                            ->hidden($masukKk)
                            ->required(fn (Get $get): bool => ! $masukKk($get)),

                        Textarea::make('catatan_pengaju')
                            ->label('Keterangan / Alasan Pindah')
                            ->placeholder('Contoh: Pindah mengikuti tempat tugas baru sesuai surat pengantar RT.')
                            ->rows(2),
                    ])
                    ->action(function (array $data): void {
                        $user = auth()->user();
                        abort_unless($user !== null, 403);

                        $rtAsal = $this->record->wilayah;
                        $desaAsal = $rtAsal?->desaInduk() ?? $user->desaWilayah();
                        $antarRt = ($data['tipe_tujuan'] ?? '') === 'dalam_desa' && ! empty($data['id_wilayah_tujuan']);
                        $anggotaSaja = ($data['jenis_mutasi'] ?? 'keluarga') === 'anggota';
                        $dataPindah = [
                            'jenis_mutasi' => $anggotaSaja ? 'anggota' : 'keluarga',
                            'id_anggota' => $anggotaSaja ? (int) $data['id_anggota'] : null,
                            'id_wilayah_tujuan' => $antarRt ? (int) $data['id_wilayah_tujuan'] : null,
                            'alamat_tujuan' => $data['alamat_tujuan'] ?? null,
                            'cara_kk' => $anggotaSaja && $antarRt ? $data['cara_kk'] : null,
                            'no_kk_tujuan' => $anggotaSaja && $antarRt ? $data['no_kk_tujuan'] : null,
                            'id_hubungan_tujuan' => $data['id_hubungan_tujuan'] ?? null,
                            'id_kepala_pengganti' => $data['id_kepala_pengganti'] ?? null,
                            'kode_pos_tujuan' => $antarRt ? KeluargaResource::kodePosRt((int) $data['id_wilayah_tujuan']) ?? $this->record->kode_pos : null,
                        ];

                        try {
                            MutasiWarga::periksaFormulir($dataPindah, $this->record);
                        } catch (ValidationException $e) {
                            $awalan = 'mountedActions.'.(count($this->mountedActions) - 1).'.data.';
                            throw ValidationException::withMessages(Arr::prependKeysWith($e->errors(), $awalan));
                        }

                        $langsung = ! $user->isAdminRt() && ! $user->isAdminRw();
                        $target = $anggotaSaja ? Anggota::findOrFail($dataPindah['id_anggota']) : $this->record;
                        $tujuan = MutasiWarga::labelTujuan($dataPindah);
                        $ringkasan = $anggotaSaja
                            ? "Mutasi Pindah Anggota '{$target->nama_lengkap}' ke {$tujuan} (Asal: ".($rtAsal?->alamatLengkap() ?? '—').').'
                            : "Mutasi Pindah Keluarga 'KK ".($this->record->kepala?->nama_lengkap ?? $this->record->no_kk_masked)."' dari ".($rtAsal?->nama ?? 'RT')." ke {$tujuan}.";
                        $rawBefore = Arr::except($target->getRawOriginal(), ['id', 'created_at', 'updated_at']);

                        $tiket = DB::transaction(function () use ($user, $rtAsal, $desaAsal, $dataPindah, $langsung, $target, $ringkasan, $rawBefore, $data): ValidasiPerubahan {
                            $perubahan = MutasiWarga::perubahan($dataPindah, $this->record);
                            $sebelum = AuditFormatter::snapshotModel($target);
                            $tiket = ValidasiPerubahan::create([
                                'id_pengguna' => $user->id,
                                'peran_pengaju' => $user->role?->value,
                                'aksi' => 'pindah',
                                'nama_tabel' => $target->getTable(),
                                'id_record' => $target->id,
                                'id_keluarga' => $this->record->id,
                                'id_wilayah_rt' => $rtAsal?->id,
                                'id_wilayah_rw' => $rtAsal?->rwInduk()?->id,
                                'id_wilayah_desa' => $desaAsal?->id,
                                'id_wilayah_tujuan' => $dataPindah['id_wilayah_tujuan'],
                                'status' => match (true) {
                                    $langsung => ValidasiPerubahan::STATUS_DISETUJUI,
                                    $user->isAdminRt() => ValidasiPerubahan::STATUS_MENUNGGU_RW,
                                    default => ValidasiPerubahan::STATUS_MENUNGGU_DESA,
                                },
                                'ringkasan' => $ringkasan,
                                'catatan_pengaju' => $data['catatan_pengaju'] ?? null,
                                'id_verifikator_rw' => $langsung ? $user->id : null,
                                'waktu_verifikasi_rw' => $langsung ? now() : null,
                                'id_verifikator_desa' => $langsung ? $user->id : null,
                                'waktu_verifikasi_desa' => $langsung ? now() : null,
                                'payload' => [
                                    'ringkasan' => $ringkasan,
                                    'kalimat' => [$ringkasan],
                                    'perubahan' => $perubahan,
                                    'sebelum' => $sebelum,
                                    'sesudah' => $sebelum,
                                    'raw_before' => $rawBefore,
                                    'deferred' => ! $langsung,
                                    'data_pindah' => $dataPindah,
                                ],
                            ]);
                            if ($langsung) {
                                MutasiWarga::terapkan($dataPindah, (int) $this->record->id);
                                MutasiWarga::beriTahuRtTujuan($tiket, $dataPindah);
                            }

                            return $tiket;
                        });

                        Notification::make()
                            ->title($langsung ? 'Pindah disahkan' : 'Pengajuan pindah terkirim')
                            ->body(match ($tiket->status) {
                                ValidasiPerubahan::STATUS_MENUNGGU_RW => 'Pengajuan mutasi telah dikirim ke Admin RW untuk diverifikasi lalu diteruskan ke Desa. Data utama belum berubah sampai disahkan oleh Kepala Desa.',
                                ValidasiPerubahan::STATUS_MENUNGGU_DESA => 'Pengajuan mutasi telah dikirim ke Admin Desa / Kepala Desa untuk pengesahan. Data utama belum berubah sampai disahkan oleh Kepala Desa.',
                                default => 'Mutasi pindah telah langsung disahkan.',
                            })
                            ->success()
                            ->send();

                        if ($langsung) {
                            $this->record->refresh();
                        } else {
                            $this->redirect(KonfirmasiPengajuan::urlForTickets([$tiket->id]), navigate: true);
                        }
                    }),
                Action::make('pulihkan_anggota')
                    ->label('Pulihkan Anggota Terhapus')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('gray')
                    ->modalSubmitAction(fn (Action $action): Action => $action->color('primary'))
                    ->visible(fn (): bool => $this->arsipAnggota()->isNotEmpty()
                        && (! $this->record->isLocked() || (bool) auth()->user()?->isSuperadmin()))
                    ->requiresConfirmation()
                    ->modalHeading('Pulihkan Anggota dari Arsip')
                    ->modalDescription('Seluruh anggota yang diarsipkan (terhapus) pada Kartu Keluarga ini akan dikembalikan menjadi anggota aktif di KK ini.')
                    ->action(function (): void {
                        // Satu per satu, supaya tercatat di log dan melewati persetujuan.
                        $arsip = $this->arsipAnggota();
                        $arsip->each(fn (Anggota $a) => $a->restore());
                        $tiket = AuditObserver::popLastCreatedTicketIds();
                        if ($tiket !== []) {
                            $this->redirect(KonfirmasiPengajuan::urlForTickets($tiket), navigate: true);

                            return;
                        }

                        Notification::make()
                            ->title("{$arsip->count()} anggota berhasil dipulihkan ke KK ini")
                            ->success()
                            ->send();
                    }),
                Action::make('toggle_lock')
                    ->label(fn (): string => $this->record->isLocked() ? 'Buka Kunci' : 'Kunci Data')
                    ->icon(fn (): string => $this->record->isLocked() ? 'heroicon-o-lock-open' : 'heroicon-s-lock-closed')
                    ->color('gray')
                    ->modalSubmitAction(fn (Action $action): Action => $action->color('primary'))
                    ->visible(fn (): bool => (bool) auth()->user()?->isSuperadmin())
                    ->requiresConfirmation()
                    ->modalHeading(fn (): string => $this->record->isLocked() ? 'Buka Kunci Data Keluarga' : 'Kunci Data Keluarga')
                    ->modalDescription(fn (): string => $this->record->isLocked()
                        ? 'Data keluarga ini akan dibuka kuncinya agar admin RT/RW dapat mengedit kembali.'
                        : 'Data keluarga ini akan dikunci. Hanya Superadmin yang dapat mengubah atau menghapus data ini.'
                    )
                    ->action(function (): void {
                        $this->record->update(['is_locked' => ! $this->record->is_locked]);
                        Notification::make()
                            ->title($this->record->is_locked ? 'Data keluarga berhasil dikunci' : 'Kunci data keluarga berhasil dibuka')
                            ->success()
                            ->send();
                    }),
                ActionGroup::make([
                    DeleteAction::make()
                        ->disabled(fn (): bool => $this->record->isLocked() && ! (bool) auth()->user()?->isSuperadmin())
                        ->successRedirectUrl(function (): ?string {
                            $ticketIds = AuditObserver::popLastCreatedTicketIds();

                            return $ticketIds !== [] ? KonfirmasiPengajuan::urlForTickets($ticketIds) : null;
                        }),
                ])->dropdown(false),
            ])
                ->label('Lainnya')
                ->icon('heroicon-m-ellipsis-vertical')
                ->color('gray')
                ->button()
                ->dropdownPlacement('bottom-end')
                ->extraAttributes(['class' => 'rd-desktop-saja']),
        ];
    }
}
