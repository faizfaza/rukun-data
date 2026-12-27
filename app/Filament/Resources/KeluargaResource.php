<?php

namespace App\Filament\Resources;

use App\Filament\Resources\KeluargaResource\Pages;
use App\Filament\Schemas\Profil;
use App\Models\Anggota;
use App\Models\Keluarga;
use App\Models\RefAgama;
use App\Models\RefHubungan;
use App\Models\RefPekerjaan;
use App\Models\RefPendidikan;
use App\Models\Wilayah;
use App\Support\AturanKeluarga;
use App\Support\SensitiveData;
use App\Support\WilayahAccess;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component as LivewireComponent;

// PRD §6/§7: entri keluarga + anggota dalam satu halaman dan satu transaksi;
// daftar hanya menampilkan No KK tersamar, pencarian via hash (§9.4).
class KeluargaResource extends Resource
{
    protected static ?string $model = Keluarga::class;

    // Slug tanpa "s": /admin/keluarga, bukan /admin/keluargas.
    protected static ?string $slug = 'keluarga';

    protected static ?string $navigationLabel = 'Keluarga';

    // Fase 3.6: daftar datar keluarga tidak masuk menu; halaman buat, edit, dan
    // view tetap dipakai dari tree (Jelajah Wilayah).
    protected static bool $shouldRegisterNavigation = false;

    protected static string|\UnitEnum|null $navigationGroup = 'Pendataan';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Wilayah')
                ->description(fn (): string => auth()->user()?->isSuperadmin() || auth()->user()?->isAdmin()
                    ? 'Pilih berurutan dari provinsi sampai RT.'
                    : 'Wilayah penugasan RT tempat keluarga ini didaftarkan.'
                )
                ->schema([
                    Select::make('provinsi_id')
                        ->label('1. Provinsi')
                        ->options(fn (): array => Wilayah::operasional()->where('level', 'provinsi')->orderBy('nama')->pluck('nama', 'id')->all())
                        ->searchable()
                        ->preload()
                        ->live()
                        ->dehydrated(false)
                        ->visible(fn (): bool => (bool) (auth()->user()?->isSuperadmin() || auth()->user()?->isAdmin()))
                        ->disabled(fn (): bool => (bool) request()->integer('id_wilayah'))
                        ->afterStateUpdated(function (Set $set): void {
                            $set('kabkota_id', null);
                            $set('kecamatan_id', null);
                            $set('kelurahan_id', null);
                            $set('rw_id', null);
                            $set('id_wilayah', null);
                        }),

                    Select::make('kabkota_id')
                        ->label('2. Kabupaten/Kota')
                        ->options(fn (Get $get): array => Wilayah::operasional()->where('level', 'kabupaten_kota')
                            ->when($get('provinsi_id'), fn (Builder $q, $pid): Builder => $q->where('parent_id', $pid))
                            ->orderBy('nama')
                            ->pluck('nama', 'id')
                            ->all()
                        )
                        ->searchable()
                        ->preload()
                        ->live()
                        ->dehydrated(false)
                        ->visible(fn (): bool => (bool) (auth()->user()?->isSuperadmin() || auth()->user()?->isAdmin()))
                        ->disabled(fn (Get $get): bool => (bool) request()->integer('id_wilayah') || blank($get('provinsi_id')))
                        ->afterStateUpdated(function (Set $set): void {
                            $set('kecamatan_id', null);
                            $set('kelurahan_id', null);
                            $set('rw_id', null);
                            $set('id_wilayah', null);
                        }),

                    Select::make('kecamatan_id')
                        ->label('3. Kecamatan')
                        ->options(fn (Get $get): array => Wilayah::operasional()->where('level', 'kecamatan')
                            ->when($get('kabkota_id'), fn (Builder $q, $kid): Builder => $q->where('parent_id', $kid))
                            ->orderBy('nama')
                            ->pluck('nama', 'id')
                            ->all()
                        )
                        ->searchable()
                        ->preload()
                        ->live()
                        ->dehydrated(false)
                        ->visible(fn (): bool => (bool) (auth()->user()?->isSuperadmin() || auth()->user()?->isAdmin()))
                        ->disabled(fn (Get $get): bool => (bool) request()->integer('id_wilayah') || blank($get('kabkota_id')))
                        ->afterStateUpdated(function (Set $set): void {
                            $set('kelurahan_id', null);
                            $set('rw_id', null);
                            $set('id_wilayah', null);
                        }),

                    Select::make('kelurahan_id')
                        ->label('4. Desa/Kelurahan')
                        ->options(fn (Get $get): array => Wilayah::operasional()->where('level', 'desa')
                            ->when($get('kecamatan_id'), fn (Builder $q, $kid): Builder => $q->where('parent_id', $kid))
                            ->orderBy('nama')
                            ->pluck('nama', 'id')
                            ->all()
                        )
                        ->searchable()
                        ->preload()
                        ->live()
                        ->dehydrated(false)
                        ->visible(fn (): bool => (bool) (auth()->user()?->isSuperadmin() || auth()->user()?->isAdmin()))
                        ->disabled(fn (Get $get): bool => (bool) request()->integer('id_wilayah') || blank($get('kecamatan_id')))
                        ->afterStateUpdated(function (Set $set): void {
                            $set('rw_id', null);
                            $set('id_wilayah', null);
                        }),

                    Select::make('rw_id')
                        ->label('5. RW')
                        ->options(function (Get $get): array {
                            $desaId = $get('kelurahan_id');
                            if (! $desaId) {
                                return [];
                            }

                            $dusunIds = Wilayah::operasional()->where('level', 'dusun')
                                ->where('parent_id', $desaId)
                                ->pluck('id')
                                ->all();

                            return Wilayah::operasional()->where('level', 'rw')
                                ->where(function (Builder $q) use ($desaId, $dusunIds): void {
                                    $q->where('parent_id', $desaId);
                                    if ($dusunIds !== []) {
                                        $q->orWhereIn('parent_id', $dusunIds);
                                    }
                                })
                                ->with('parent')
                                ->orderBy('kode')
                                ->get()
                                ->mapWithKeys(function (Wilayah $w): array {
                                    if ($w->parent?->level === 'dusun') {
                                        $dusunNama = str_starts_with(strtolower($w->parent->nama), 'dusun')
                                            ? $w->parent->nama
                                            : "Dusun {$w->parent->nama}";

                                        return [$w->id => "{$w->nama} ({$dusunNama})"];
                                    }

                                    return [$w->id => "{$w->nama} (RW Langsung)"];
                                })
                                ->all();
                        })
                        ->searchable()
                        ->preload()
                        ->live()
                        ->dehydrated(false)
                        ->visible(fn (): bool => (bool) (auth()->user()?->isSuperadmin() || auth()->user()?->isAdmin()))
                        ->disabled(fn (Get $get): bool => (bool) request()->integer('id_wilayah') || blank($get('kelurahan_id')))
                        ->afterStateUpdated(function (Set $set): void {
                            $set('id_wilayah', null);
                        }),

                    Select::make('id_wilayah')
                        ->label(fn (): string => auth()->user()?->isSuperadmin() || auth()->user()?->isAdmin() ? '6. RT (Tujuan)' : 'RT')
                        ->options(fn (Get $get, ?Keluarga $record): array => static::rtOptions($get('rw_id'), $get('id_wilayah') ?: $record?->id_wilayah ?: request()->integer('id_wilayah')) + ($record ? [$record->id_wilayah => $record->wilayah->alamatLengkap()] : []))
                        ->searchable()
                        ->preload()
                        ->live()
                        ->required()
                        ->default(fn (): ?int => auth()->user()?->isAdminRt()
                            ? auth()->user()->id_wilayah
                            : (request()->integer('id_wilayah') ?: null)
                        )
                        ->disabled(fn (Get $get): bool => (bool) request()->integer('id_wilayah')
                            || (bool) auth()->user()?->isAdminRt()
                            || ((auth()->user()?->isSuperadmin() || auth()->user()?->isAdmin()) && blank($get('rw_id')) && blank($get('id_wilayah')))
                        )
                        ->dehydrated()
                        ->afterStateHydrated(function (Select $component, ?int $state, Set $set, ?Keluarga $record): void {
                            $targetId = $state ?? $record?->id_wilayah ?? request()->integer('id_wilayah');
                            if (! $targetId) {
                                return;
                            }
                            $target = Wilayah::with('parent')->find($targetId);
                            if (! $target) {
                                return;
                            }
                            $ancestors = $target->ancestors()->keyBy('level');
                            $set('provinsi_id', $ancestors->get('provinsi')?->id);
                            $set('kabkota_id', $ancestors->get('kabupaten_kota')?->id);
                            $set('kecamatan_id', $ancestors->get('kecamatan')?->id);
                            $set('kelurahan_id', $ancestors->get('desa')?->id);
                            $set('rw_id', $ancestors->get('rw')?->id);
                        })
                        ->afterStateUpdated(function (?int $state, Set $set): void {
                            if (! $state) {
                                return;
                            }
                            $target = Wilayah::with('parent')->find($state);
                            if (! $target) {
                                return;
                            }
                            $ancestors = $target->ancestors()->keyBy('level');
                            $set('provinsi_id', $ancestors->get('provinsi')?->id);
                            $set('kabkota_id', $ancestors->get('kabupaten_kota')?->id);
                            $set('kecamatan_id', $ancestors->get('kecamatan')?->id);
                            $set('kelurahan_id', $ancestors->get('desa')?->id);
                            $set('rw_id', $ancestors->get('rw')?->id);
                        })
                        ->helperText(function (Get $get, ?Keluarga $record): ?string {
                            $user = auth()->user();
                            if ($user?->isAdminRt() && $user->wilayah) {
                                return null;
                            }
                            if ($user?->isAdminRw() && $user->wilayah) {
                                return "Pilih RT di bawah RW penugasan Anda: {$user->wilayah->alamatLengkap()}";
                            }

                            $rtId = $get('id_wilayah') ?: $record?->id_wilayah ?: request()->integer('id_wilayah');
                            if (! $rtId) {
                                return 'Pilih langkah 1 sampai 5 untuk memfilter RT tujuan.';
                            }
                            return null;
                        })
                        ->columnSpan(fn (): int => auth()->user()?->isSuperadmin() || auth()->user()?->isAdmin() ? 1 : 3),
                ])
                ->columns(3)
                ->columnSpanFull(),

            // DESIGN.md §7.3: tiap bagian selebar halaman dan disusun ke bawah,
            // supaya tepinya selalu sejajar walaupun isinya berbeda panjang.
            Grid::make(1)->schema([
                Section::make('Data Keluarga')->description(fn (?Keluarga $record) => $record && ! $record->wilayah->aktifEfektif() ? 'Wilayah nonaktif: koreksi data lama diperbolehkan; penambahan data baru diblokir sampai wilayah dan induknya aktif.' : null)->schema([
                    self::nomorTersamar(TextInput::make('no_kk')
                        ->label('No KK')
                        ->placeholder('16 digit angka No KK')
                        ->required()
                        ->length(16)
                        ->minLength(16)
                        ->maxLength(16)
                        ->rule('regex:/^[0-9]{16}$/')
                        ->formatStateUsing(fn (?string $state, ?Keluarga $record = null): ?string => $state ?? $record?->noKkTampil())
                        ->live(onBlur: true)
                        ->afterStateUpdated(self::periksaSaatDiisi())
                        ->rule(fn (Get $get, ?Keluarga $record = null): \Closure => self::noKkBelumTerdaftar($get, $record))
                        ->validationMessages([
                            'regex' => 'No KK harus 16 digit angka.',
                            'min' => 'No KK harus 16 digit angka.',
                            'max' => 'No KK maksimal 16 digit angka.',
                        ])
                        ->extraInputAttributes([
                            'inputmode' => 'numeric',
                            'maxlength' => '16',
                            'pattern' => '[0-9]{16}',
                            'oninput' => "this.value = this.value.replace(/[^0-9]/g, '').slice(0, 16)",
                        ])),
                    TextInput::make('kode_pos')
                        ->label('Kode Pos')
                        ->placeholder('5 digit angka')
                        ->default(fn (): ?string => self::kodePosRt(request()->integer('id_wilayah') ?: (auth()->user()?->isAdminRt() ? auth()->user()->id_wilayah : null)))
                        ->required()
                        ->length(5)
                        ->minLength(5)
                        ->maxLength(5)
                        ->rule('regex:/^[0-9]{5}$/')
                        ->validationMessages([
                            'regex' => 'Kode Pos harus 5 digit angka.',
                        ])
                        ->extraInputAttributes([
                            'inputmode' => 'numeric',
                            'maxlength' => '5',
                            'pattern' => '[0-9]{5}',
                            'oninput' => "this.value = this.value.replace(/[^0-9]/g, '').slice(0, 5)",
                        ]),
                    Textarea::make('alamat')
                        ->label('Alamat Domisili')
                        ->helperText('Alamat domisili / tempat tinggal keluarga saat ini.')
                        ->required()
                        ->maxLength(500)
                        ->live(debounce: 500)
                        ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                            if ($get('ktp_sama_domisili')) {
                                $set('alamat_ktp', $state);
                            }
                        })
                        ->formatStateUsing(fn (?string $state, ?Keluarga $record = null): ?string => $state ?? $record?->alamat)
                        ->columnSpanFull(),
                    Checkbox::make('ktp_sama_domisili')
                        ->label('Alamat KTP sama dengan domisili')
                        ->default(true)
                        ->live()
                        ->dehydrated(false)
                        ->afterStateHydrated(function (Checkbox $component, ?Keluarga $record, Set $set, Get $get): void {
                            if ($record) {
                                $isSame = blank($record->alamat_ktp) || $record->alamat_ktp === $record->alamat;
                                $set('ktp_sama_domisili', $isSame);
                                if ($isSame) {
                                    $set('alamat_ktp', $record->alamat);
                                }
                            } else {
                                $isSame = (bool) ($component->getState() ?? true);
                                $set('ktp_sama_domisili', $isSame);
                                if ($isSame && filled($get('alamat'))) {
                                    $set('alamat_ktp', $get('alamat'));
                                }
                            }
                        })
                        ->afterStateUpdated(function (Get $get, Set $set, bool $state): void {
                            if ($state) {
                                $set('alamat_ktp', $get('alamat'));
                            }
                        })
                        ->columnSpanFull(),
                    Textarea::make('alamat_ktp')
                        ->label('Alamat KTP')
                        ->helperText(fn (Get $get): string => $get('ktp_sama_domisili')
                            ? 'Alamat KTP otomatis disamakan dengan alamat domisili di atas.'
                            : 'Alamat sesuai Kartu Tanda Penduduk.'
                        )
                        ->maxLength(500)
                        ->disabled(fn (Get $get): bool => (bool) $get('ktp_sama_domisili'))
                        ->dehydrated()
                        ->formatStateUsing(function (?string $state, ?Keluarga $record, Get $get): ?string {
                            if ($get('ktp_sama_domisili')) {
                                return $get('alamat') ?: ($record?->alamat ?: $state);
                            }

                            return filled($state) ? $state : ($record?->alamat_ktp ?: ($record?->alamat ?: null));
                        })
                        ->columnSpanFull(),
                ])->columns(2),
            ])->columnSpanFull(),

            Section::make('Anggota Keluarga')->schema([
                Repeater::make('anggota')
                    ->relationship()
                    ->mutateRelationshipDataBeforeFillUsing(function (array $data, ?Keluarga $record): array {
                        $item = $record?->anggota->firstWhere('id', $data['id'] ?? null);
                        if ($item) {
                            $data['nik'] = $item->nikTampil();
                            $data['nama_lengkap'] = $item->nama_lengkap;
                            $data['nama_ayah'] = $item->nama_ayah;
                            $data['nama_ibu'] = $item->nama_ibu;
                            $data['penghasilan_bulanan'] = $item->penghasilan_bulanan;
                            $data['profil'] = $item->profil;
                            $data['status_kependudukan'] = $item->status_kependudukan ?? 'menetap';
                        }

                        return $data;
                    })
                    ->hiddenLabel()
                    ->minItems(1)
                    ->addActionLabel('Tambah anggota')
                    ->helperText('Ikon tempat sampah pada kartu anggota menghapus anggota tersebut setelah Simpan keluarga ditekan.')
                    // DESIGN.md §7.3.2: kartu anggota bisa dibuka/tutup dan kartu
                    // pertama otomatis berhubungan "Kepala keluarga".
                    ->collapsible()
                    // Saat mengedit hanya anggota tersimpan pertama yang terbuka;
                    // anggota yang baru ditambahkan selalu terbuka.
                    ->collapsed(function (?Schema $item, Repeater $component): bool {
                        $kunci = Str::afterLast((string) $item?->getStatePath(), '.');

                        return str_starts_with($kunci, 'record-')
                            && $kunci !== array_key_first($component->getRawState() ?? []);
                    })
                    ->itemLabel(function (array $state): ?string {
                        $nama = trim((string) ($state['nama_lengkap'] ?? ''));
                        $hubId = $state['id_hubungan'] ?? null;
                        $hubNama = $hubId ? RefHubungan::whereKey($hubId)->value('nama') : null;

                        $label = $nama !== '' ? $nama : 'Anggota baru';
                        if ($hubNama) {
                            $label .= " ({$hubNama})";
                        }

                        return $label;
                    })
                    ->default(fn (): array => [['id_hubungan' => RefHubungan::KEPALA, 'status_kependudukan' => 'menetap']])
                    ->columns(3)
                    ->schema([
                        self::nomorTersamar(TextInput::make('nik')
                            ->label('NIK')
                            ->placeholder('16 digit angka NIK')
                            ->required()
                            ->length(16)
                            ->minLength(16)
                            ->maxLength(16)
                            ->rule('regex:/^[0-9]{16}$/')
                            ->validationMessages([
                                'regex' => 'NIK harus tepat 16 digit angka.',
                                'min' => 'NIK harus tepat 16 digit angka.',
                                'max' => 'NIK maksimal 16 digit angka.',
                            ])
                            ->extraInputAttributes([
                                'inputmode' => 'numeric',
                                'maxlength' => '16',
                                'pattern' => '[0-9]{16}',
                                'oninput' => "this.value = this.value.replace(/[^0-9]/g, '').slice(0, 16)",
                            ])
                            ->live(onBlur: true)
                            ->afterStateUpdated(self::isiOtomatis('nik'))
                            ->afterStateUpdated(self::periksaUmurSaatDiisi())
                            ->afterStateUpdated(self::periksaSaatDiisi())
                            ->rule(fn (Get $get, LivewireComponent $livewire, ?Anggota $record = null): \Closure => self::nikBelumTerdaftar($get, $record, $livewire))
                            ->formatStateUsing(fn (?string $state, ?Anggota $record = null): ?string => $state ?? $record?->nikTampil())),
                        TextInput::make('nama_lengkap')
                            ->label('Nama lengkap')
                            ->required()
                            ->maxLength(100)
                            ->live(onBlur: true)
                            ->afterStateUpdated(self::isiOtomatis('nama_lengkap'))
                            ->dehydrateStateUsing(fn (?string $state): string => Str::squish((string) $state))
                            ->formatStateUsing(fn (?string $state, ?Anggota $record = null): ?string => $state ?? $record?->nama_lengkap),
                        Select::make('jenis_kelamin')
                            ->label('Jenis kelamin')
                            ->options(fn (Get $get, mixed $state): array => self::pilihanUmur('jenis_kelamin', ['L' => 'Laki-laki', 'P' => 'Perempuan'], $get, $state))
                            ->required()
                            ->live()
                            ->afterStateUpdated(self::isiOtomatis('jenis_kelamin'))
                            ->afterStateUpdated(self::periksaUmurSaatDiisi()),
                        TextInput::make('tempat_lahir')
                            ->label('Tempat lahir')
                            ->required()
                            ->maxLength(50),
                        DatePicker::make('tanggal_lahir')
                            ->label('Tanggal lahir')
                            ->required()
                            ->maxDate(now())
                            ->live(onBlur: true)
                            ->afterStateUpdated(self::isiOtomatis('tanggal_lahir'))
                            ->afterStateUpdated(self::periksaUmurSaatDiisi())
                            ->helperText(fn (?string $state): ?string => self::teksUmur($state)),
                        Select::make('status_kependudukan')
                            ->label('Status Kependudukan')
                            ->options([
                                'menetap' => 'Menetap (Aktif)',
                                'pindah' => 'Pindah',
                                'meninggal' => 'Meninggal Dunia',
                            ])
                            ->default('menetap')
                            ->live()
                            ->helperText(fn (Get $get): ?string => (int) $get('id_hubungan') === RefHubungan::KEPALA
                                ? 'Jika Kepala Keluarga diubah ke Pindah/Menetap, anggota lain otomatis ikut menyesuaikan (masih bisa diubah per orang).'
                                : null)
                            ->afterStateUpdated(self::isiOtomatis('status_kependudukan'))
                            ->afterStateUpdated(self::periksaUmurSaatDiisi())
                            ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                                if ((int) $get('id_hubungan') !== RefHubungan::KEPALA || ! in_array($state, ['pindah', 'menetap'], true)) {
                                    return;
                                }

                                $semuaAnggota = $get('../../anggota');
                                if (! is_array($semuaAnggota)) {
                                    return;
                                }

                                foreach ($semuaAnggota as $key => $row) {
                                    $statusLama = $row['status_kependudukan'] ?? 'menetap';
                                    if ($statusLama !== 'meninggal') {
                                        $set("../../anggota.{$key}.status_kependudukan", $state);
                                    }
                                }
                            }),
                        Profil::tanggalMeninggal(),
                        self::setelahTanggalLahir(Select::make('id_hubungan')
                            ->label('Hubungan')
                            ->options(fn (Get $get, mixed $state): array => self::pilihanUmur('id_hubungan', RefHubungan::orderBy('id')->pluck('nama', 'id')->all(), $get, $state))
                            ->required()
                            ->live()
                            ->afterStateUpdated(self::isiOtomatis('id_hubungan'))
                            ->afterStateUpdated(self::periksaUmurSaatDiisi())),
                        self::setelahTanggalLahir(Select::make('status_kawin')->live()
                            ->label('Status kawin')
                            ->options(fn (Get $get, mixed $state): array => self::pilihanUmur('status_kawin', ['belum_kawin' => 'Belum kawin', 'kawin' => 'Kawin', 'cerai_hidup' => 'Cerai hidup', 'cerai_mati' => 'Cerai mati'], $get, $state))
                            ->required()
                            ->afterStateUpdated(self::isiOtomatis('status_kawin'))
                            ->afterStateUpdated(self::periksaUmurSaatDiisi())),
                        Select::make('id_agama')
                            ->label('Agama')
                            ->options(RefAgama::orderBy('id')->pluck('nama', 'id'))
                            ->required()
                            ->live()
                            ->afterStateUpdated(self::isiOtomatis('id_agama')),
                        self::setelahTanggalLahir(Select::make('id_pendidikan')
                            ->label('Pendidikan')
                            ->options(fn (Get $get, mixed $state): array => self::pilihanUmur('id_pendidikan', AturanKeluarga::namaPendidikan(), $get, $state))
                            ->required()
                            ->live()
                            ->afterStateUpdated(self::periksaUmurSaatDiisi())),
                        self::setelahTanggalLahir(Select::make('id_pekerjaan')
                            ->label('Pekerjaan')
                            ->options(fn (Get $get, mixed $state): array => self::pilihanUmur('id_pekerjaan', AturanKeluarga::namaPekerjaan(), $get, $state))
                            ->required()
                            ->live()
                            ->afterStateUpdated(self::periksaUmurSaatDiisi())),
                        TextInput::make('penghasilan_bulanan')
                            ->label('Penghasilan/bulan (Rp)')
                            ->live(onBlur: true)
                            ->afterStateUpdated(self::periksaUmurSaatDiisi())
                            ->disabled($belumBekerja = fn (Get $get, mixed $state): bool => blank($state) && (blank($get('tanggal_lahir')) || self::pilihanUmur('penghasilan_bulanan', ['1' => ''], $get, null) === []))
                            ->extraAttributes(fn (Get $get, mixed $state): array => $belumBekerja($get, $state) ? ['style' => 'opacity: .5'] : [])
                            ->dehydrated()
                            ->numeric()
                            ->minValue(0)
                            ->formatStateUsing(fn ($state, ?Anggota $record = null) => $state ?? $record?->penghasilan_bulanan),
                        TextInput::make('nama_ayah')
                            ->label('Nama ayah')
                            ->formatStateUsing(fn (?string $state, ?Anggota $record = null): ?string => $state ?? $record?->nama_ayah),
                        TextInput::make('nama_ibu')
                            ->label('Nama ibu')
                            ->formatStateUsing(fn (?string $state, ?Anggota $record = null): ?string => $state ?? $record?->nama_ibu),
                        ...Profil::anggota(),
                    ])
                    ->columnSpanFull(),
            ])->columnSpanFull(),

            Section::make('Ekonomi dan Aset (opsional)')->schema([
                Repeater::make('ekonomi')
                    ->relationship()
                    ->mutateRelationshipDataBeforeFillUsing(function (array $data, ?Keluarga $record): array {
                        $item = $record?->ekonomi->firstWhere('id', $data['id'] ?? null);
                        if ($item) {
                            $data['kategori_ekonomi'] = $item->kategori_ekonomi;
                        }

                        return $data;
                    })
                    ->label('Kategori ekonomi')
                    ->hiddenLabel()
                    ->extraAttributes(['class' => 'rd-tanpa-judul'])
                    ->maxItems(1)
                    ->defaultItems(0)
                    ->addActionLabel('Tambah data ekonomi')
                    ->columns(2)
                    ->schema([
                        TextInput::make('tahun_data')
                            ->label('Tahun')
                            ->required()
                            ->numeric()
                            ->minValue(2000)
                            ->maxValue((int) now()->format('Y'))
                            ->default((int) now()->format('Y')),
                        Select::make('kategori_ekonomi')
                            ->label('Kategori')
                            ->options([
                                'Miskin' => 'Miskin',
                                'Rentan Miskin' => 'Rentan Miskin',
                                'Menengah' => 'Menengah',
                                'Mampu' => 'Mampu',
                            ])
                            ->required(),
                    ]),
                Repeater::make('aset')
                    ->relationship('aset')
                    ->label('Aset (opsional)')
                    ->extraAttributes(['class' => 'rd-tanpa-judul'])
                    ->defaultItems(0)
                    ->addActionLabel('Tambah aset')
                    ->columns(2)
                    ->schema([
                        Select::make('jenis_aset')
                            ->label('Jenis aset')
                            ->options([
                                'Internet / WiFi' => 'Internet / WiFi',
                                'PDAM / Air Bersih' => 'PDAM / Air Bersih',
                                'Listrik PLN' => 'Listrik PLN',
                                'Sepeda Motor' => 'Sepeda Motor',
                                'Mobil' => 'Mobil',
                                'Smartphone / Komputer' => 'Smartphone / Komputer',
                                'Rumah Pribadi' => 'Rumah Pribadi',
                                'Tanah / Lahan' => 'Tanah / Lahan',
                                'Lainnya' => 'Lainnya',
                            ])
                            ->required(),
                        TextInput::make('keterangan')
                            ->label('Keterangan')
                            ->placeholder('Contoh: Indihome 50Mbps, 1 Vario')
                            ->maxLength(255),
                    ]),
            ])->collapsible()->columnSpanFull(),
        ])
            ->columns(1);
    }

    /** Isian otomatis antarkartu anggota; aturannya ada di AturanKeluarga. */
    private static function isiOtomatis(string $kolom): \Closure
    {
        return function (Field $component, Get $get, Set $set, mixed $old) use ($kolom): void {
            $semuaAnggota = $get('../../anggota');
            if (! is_array($semuaAnggota)) {
                return;
            }

            $kunci = Str::afterLast($component->getContainer()->getStatePath(), '.');
            foreach (AturanKeluarga::isianOtomatis($semuaAnggota, $kunci, $kolom, $old, self::acuanIsianOtomatis()) as $path => $nilai) {
                $set("../../anggota.{$path}", $nilai);
            }
        };
    }

    /** @return array{tidak_bekerja: ?int, tidak_sekolah: ?int} */
    public static function acuanIsianOtomatis(): array
    {
        return [
            'tidak_bekerja' => RefPekerjaan::where('nama', 'Tidak Bekerja')->value('id'),
            'tidak_sekolah' => RefPendidikan::where('nama', 'Tidak Sekolah')->value('id'),
        ];
    }

    /**
     * Menolak penyimpanan bila aturan antaranggota dilanggar; pesannya muncul
     * tepat di isian yang salah. Kesalahan yang sudah ada di data lama tidak
     * menahan perubahan lain, supaya KK lama tetap bisa diubah.
     *
     * @param  array<array-key, array<string, mixed>>  $rows
     */
    public static function pastikanAturan(array $rows, ?Keluarga $lama = null): void
    {
        $tersimpan = $lama ? Arr::prependKeysWith(Anggota::barisAturan($lama->id), 'record-') : [];
        foreach (array_intersect_key($rows, $tersimpan) as $kunci => $row) {
            // Admin RW hanya memegang nomor tersamar, jadi yang diperiksa nomor aslinya.
            if (! preg_match('/^\d{16}$/', (string) ($row['nik'] ?? ''))) {
                $rows[$kunci]['nik'] = $tersimpan[$kunci]['nik'];
            }
        }

        $galat = array_diff_assoc(AturanKeluarga::periksa($rows), AturanKeluarga::periksa($tersimpan));
        foreach ($rows as $kunci => $row) {
            $kembali = ($tersimpan[$kunci]['status_kependudukan'] ?? null) === 'pindah' && ($row['status_kependudukan'] ?? null) !== 'pindah';
            $pesan = $kembali ? Anggota::pesanNikBentrok((string) $row['nik'], Anggota::find((int) Str::after((string) $kunci, 'record-')), $row['status_kependudukan'] ?? null) : null;
            if ($pesan !== null) {
                $galat["{$kunci}.status_kependudukan"] = $pesan;
            }
        }

        if ($galat !== []) {
            throw ValidationException::withMessages(Arr::prependKeysWith($galat, 'data.anggota.'));
        }
    }

    /**
     * Pilihan yang mustahil untuk umur anggota ini tidak ditawarkan.
     *
     * @param  array<array-key, string>  $pilihan
     * @return array<array-key, string>
     */
    public static function pilihanUmur(string $kolom, array $pilihan, Get $get, mixed $terpilih): array
    {
        return AturanKeluarga::pilihan($kolom, $pilihan, self::barisUmur($get), $terpilih);
    }

    /**
     * Isian yang pilihannya bergantung umur menunggu Tanggal lahir, supaya
     * mengisi dari atas ke bawah tidak pernah menghasilkan data yang mustahil.
     */
    public static function setelahTanggalLahir(Select $field): Select
    {
        $menunggu = fn (Get $get, mixed $state): bool => blank($state) && blank($get('tanggal_lahir'));

        return $field
            ->disabled($menunggu)
            ->dehydrated()
            ->placeholder(fn (Get $get, mixed $state): string => $menunggu($get, $state) ? 'Isi Tanggal lahir dulu' : __('filament-forms::components.select.placeholder'))
            ->extraAttributes(fn (Get $get, mixed $state): array => $menunggu($get, $state) ? ['style' => 'opacity: .5'] : []);
    }

    /** @return array<string, mixed> */
    private static function barisUmur(Get $get): array
    {
        $row = [];
        foreach (['tanggal_lahir', 'status_kependudukan', 'jenis_kelamin', 'status_kawin', 'id_pendidikan', 'id_pekerjaan', 'id_hubungan', 'penghasilan_bulanan'] as $k) {
            $row[$k] = $get($k);
        }
        $row['profil'] = ['tanggal_meninggal' => $get('profil.tanggal_meninggal'), 'status_sekolah' => $get('profil.status_sekolah')];

        return $row;
    }

    /** Isian yang menjadi mustahil langsung ditandai, tidak menunggu tombol simpan. */
    public static function periksaUmurSaatDiisi(): \Closure
    {
        return function (Field $component, LivewireComponent $livewire, Get $get): void {
            $dasar = $component->getContainer()->getStatePath();
            $row = self::barisUmur($get);
            foreach (AturanKeluarga::KOLOM_UMUR as $kolom) {
                $livewire->resetErrorBag("{$dasar}.{$kolom}");
                if (($pesan = AturanKeluarga::mustahil($kolom, data_get($row, $kolom), $row)) !== null) {
                    $livewire->addError("{$dasar}.{$kolom}", $pesan);
                }
            }
        };
    }

    public static function teksUmur(mixed $tanggalLahir): ?string
    {
        $umur = AturanKeluarga::umur($tanggalLahir);

        return $umur === null ? null : "Umur {$umur} tahun.";
    }

    /** Nomor ganda langsung diberi tahu di isiannya, termasuk milik wilayah lain dan yang ada di arsip. */
    public static function nikBelumTerdaftar(Get $get, ?Anggota $anggota, mixed $halaman): \Closure
    {
        $keluarga = $halaman instanceof EditRecord ? $halaman->getRecord() : null;

        return function (string $attribute, mixed $value, \Closure $fail) use ($get, $anggota, $keluarga): void {
            $pesan = filled($value) ? Anggota::pesanNikBentrok((string) $value, $anggota, $get('status_kependudukan'), $keluarga instanceof Keluarga ? $keluarga->id : null) : null;
            if ($pesan !== null) {
                $fail($pesan);
            }
        };
    }

    public static function noKkBelumTerdaftar(Get $get, ?Keluarga $keluarga): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($get, $keluarga): void {
            $masihMenetap = collect($get('anggota'))->contains(fn (array $row): bool => ($row['status_kependudukan'] ?? 'menetap') === 'menetap');
            $pesan = filled($value) ? Keluarga::pesanNoKkBentrok((string) $value, $keluarga, $masihMenetap, ((int) $get('id_wilayah')) ?: null) : null;
            if ($pesan !== null) {
                $fail($pesan);
            }
        };
    }

    /**
     * Nomor milik data tersimpan hanya terbaca oleh yang berhak. Admin RW melihat
     * versi tersamar dan isiannya terkunci, jadi nomor penuh tidak pernah dikirim
     * ke browsernya.
     */
    public static function nomorTersamar(TextInput $field): TextInput
    {
        $tersamar = fn (?Model $record = null): bool => $record !== null && ! auth()->user()?->bolehLihatDataPenuh();

        return $field
            ->disabled($tersamar)
            ->validatedWhenNotDehydrated(false)
            ->prefixIcon(fn (?Model $record = null): ?string => $tersamar($record) ? 'heroicon-m-lock-closed' : null)
            ->helperText(fn (?Model $record = null): ?string => $tersamar($record) ? 'Disamarkan. Hanya Admin RT dan Desa yang bisa mengubahnya.' : null);
    }

    public static function periksaSaatDiisi(): \Closure
    {
        return function (Field $component, LivewireComponent $livewire, mixed $state): void {
            if (filled($state)) {
                $livewire->validateOnly($component->getStatePath());
            }
        };
    }

    /** Kode pos tetangga satu RT, supaya tidak perlu diketik ulang di tiap KK. */
    public static function kodePosRt(?int $idRt): ?string
    {
        return $idRt ? Keluarga::where('id_wilayah', $idRt)->latest('id')->value('kode_pos') : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // §7.4: daftar menampilkan No KK tersamar; mask dihitung di
                // server, nilai utuh tidak pernah dirender di daftar (§7.5).
                TextColumn::make('no_kk_masked')
                    ->label('No KK')
                    // DESIGN.md §7.2: ikon gembok menandai kolom tersamarkan.
                    ->icon('heroicon-m-lock-closed')
                    ->iconColor('gray')
                    ->getStateUsing(fn (Keluarga $record): ?string => $record->no_kk_masked),
                IconColumn::make('is_locked')
                    ->label('Kunci')
                    ->boolean()
                    ->trueIcon('heroicon-s-lock-closed')
                    ->falseIcon('heroicon-o-lock-open')
                    ->trueColor('danger')
                    ->falseColor('gray')
                    ->tooltip(fn (Keluarga $record): string => $record->isLocked() ? 'Data terkunci (Hanya Superadmin yang dapat mengubah)' : 'Data terbuka'),
                TextColumn::make('kepala.nama_lengkap')
                    ->label('Kepala keluarga'),
                TextColumn::make('wilayah.nama')
                    ->label('RT'),
                TextColumn::make('anggota_count')
                    ->label('Anggota Aktif')
                    ->counts('anggota'),
                TextColumn::make('anggota_trashed_count')
                    ->label('Arsip Anggota')
                    ->counts('anggotaTrashed')
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray'),
                TextColumn::make('kode_pos')
                    ->label('Kode pos'),
                TextColumn::make('created_at')
                    ->label('Dibuat')
                    ->dateTime('d M Y H.i')
                    ->sortable(),
            ])
            // DESIGN.md §8: baris selang seling sangat tipis.
            ->striped()
            ->stackedOnMobile()
            // Kotak cari: No KK / NIK persis, atau nama anggota (indeks butir).
            ->searchable()
            ->searchPlaceholder('Cari nama, No KK, atau NIK')
            ->searchUsing(fn (Builder $query, string $search): Builder => static::applyPencarian($query, $search))
            // DESIGN.md §9.4: keadaan kosong mengajak bertindak.
            ->emptyStateHeading('Belum ada data keluarga')
            ->emptyStateDescription('Pilih Tambah keluarga untuk memulai.')
            ->filters([
                Filter::make('no_kk')
                    ->form([TextInput::make('no_kk')->label('No KK persis')->length(16)->helperText('Masukkan nomor lengkap 16 digit.')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['no_kk'] ?? null),
                        fn (Builder $query): Builder => $query->where(
                            'no_kk_hash',
                            SensitiveData::hash(SensitiveData::digits($data['no_kk']))
                        ),
                    )),
                Filter::make('nik')
                    ->form([TextInput::make('nik')->label('NIK anggota persis')->length(16)->helperText('Masukkan nomor lengkap 16 digit.')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['nik'] ?? null),
                        fn (Builder $query): Builder => $query->whereHas(
                            'anggota',
                            fn (Builder $query): Builder => $query->where(
                                'nik_hash',
                                SensitiveData::hash(SensitiveData::digits($data['nik']))
                            ),
                        ),
                    )),
                Filter::make('punya_arsip_anggota')
                    ->label('Memiliki Anggota di Arsip (Terhapus)')
                    ->query(fn (Builder $query): Builder => $query->whereHas('anggotaTrashed')),
                TrashedFilter::make()
                    ->label('Status Arsip KK'),
            ])
            ->actions([
                ViewAction::make()->iconButton()->tooltip('Lihat'),
                Action::make('cetak')
                    ->icon('heroicon-o-printer')
                    ->iconButton()
                    ->tooltip('Cetak Kartu Keluarga')
                    ->color('gray')
                    ->url(fn (Keluarga $record): string => route('keluarga.cetak', $record))
                    ->openUrlInNewTab(),
                Action::make('toggle_lock')
                    ->extraAttributes(['class' => 'rd-desktop-saja'])
                    ->icon(fn (Keluarga $record): string => $record->isLocked() ? 'heroicon-o-lock-open' : 'heroicon-s-lock-closed')
                    ->iconButton()
                    ->tooltip(fn (Keluarga $record): string => $record->isLocked() ? 'Buka Kunci' : 'Kunci Data')
                    ->color('gray')
                    ->modalSubmitAction(fn (Action $action): Action => $action->color('primary'))
                    ->visible(fn (): bool => (bool) auth()->user()?->isSuperadmin())
                    ->requiresConfirmation()
                    ->modalHeading(fn (Keluarga $record): string => $record->isLocked() ? 'Buka Kunci Data Keluarga' : 'Kunci Data Keluarga')
                    ->modalDescription(fn (Keluarga $record): string => $record->isLocked()
                        ? 'Data keluarga ini akan dibuka kuncinya agar admin RT/RW dapat mengedit kembali.'
                        : 'Data keluarga ini akan dikunci. Hanya Superadmin yang dapat mengubah atau menghapus data ini.'
                    )
                    ->action(function (Keluarga $record): void {
                        $record->update(['is_locked' => ! $record->is_locked]);
                        Notification::make()
                            ->title($record->is_locked ? 'Data keluarga berhasil dikunci' : 'Kunci data keluarga berhasil dibuka')
                            ->success()
                            ->send();
                    }),
                EditAction::make()
                    ->iconButton()
                    ->tooltip('Ubah')
                    ->disabled(fn (Keluarga $record): bool => $record->isLocked() && ! (bool) auth()->user()?->isSuperadmin()),
                DeleteAction::make()
                    ->iconButton()
                    ->tooltip('Hapus (Arsipkan)')
                    ->disabled(fn (Keluarga $record): bool => $record->isLocked() && ! (bool) auth()->user()?->isSuperadmin()),
                RestoreAction::make()->iconButton()->tooltip('Pulihkan')
                    ->hidden(fn (Keluarga $record): bool => ! $record->trashed() || $record->pengajuanGagal()),
            ])
            ->bulkActions([DeleteBulkAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListKeluarga::route('/'),
            'create' => Pages\CreateKeluarga::route('/create'),
            'view' => Pages\ViewKeluarga::route('/{record}'),
            'edit' => Pages\EditKeluarga::route('/{record}/edit'),
        ];
    }

    // Pencarian: No KK / NIK persis (hash) atau nama anggota (indeks butir).
    protected static function applyPencarian(Builder $query, string $search): Builder
    {
        $digits = SensitiveData::digits($search);
        $tokens = SensitiveData::nameTokens($search);
        $isNik = strlen($digits) === 16;

        if (! $isNik && ($tokens === [])) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $query) use ($digits, $tokens, $isNik): void {
            if ($isNik) {
                $hash = SensitiveData::hash($digits);

                $query->orWhere('no_kk_hash', $hash)
                    ->orWhereHas('anggota', fn (Builder $query): Builder => $query->where('nik_hash', $hash));
            }

            if ($tokens !== []) {
                $query->orWhereHas('anggota', function (Builder $query) use ($tokens): void {
                    foreach ($tokens as $token) {
                        $query->where('nama_tokens', 'like', '%'.$token.'%');
                    }
                });
            }
        });
    }

    // Pilihan RT dibatasi ke wilayah pengguna (PRD F2); mendukung filter bertingkat rwId.
    /** @return array<int, string> */
    public static function rtOptions(?int $rwId = null, ?int $selectedId = null): array
    {
        $user = auth()->user();

        // 1. Petugas RT: hanya RT penugasan
        if ($user?->isAdminRt() && $user->id_wilayah) {
            $rt = $user->wilayah;

            return $rt ? [$rt->id => "{$rt->nama} ({$rt->rantaiIndukNama()})"] : [];
        }

        // 2. Petugas RW: hanya RT di bawah RW penugasan
        if ($user?->isAdminRw() && $user->id_wilayah) {
            return Wilayah::operasional()->where('level', 'rt')
                ->where('parent_id', $user->id_wilayah)
                ->orderBy('kode')
                ->pluck('nama', 'id')
                ->all();
        }

        // 3. Jika ada RW terpilih pada cascading dropdown
        if ($rwId) {
            return Wilayah::operasional()->where('level', 'rt')
                ->where('parent_id', $rwId)
                ->orderBy('kode')
                ->pluck('nama', 'id')
                ->all();
        }

        // 4. Jika ada selectedId (misal edit atau dipanggil via query/test)
        if ($selectedId) {
            $rt = Wilayah::find($selectedId);
            if ($rt) {
                return [$rt->id => "{$rt->nama} ({$rt->rantaiIndukNama()})"];
            }
        }

        // 5. Fallback semua RT yang diizinkan
        $ids = WilayahAccess::allowedRtIds($user);
        $query = Wilayah::operasional()
            ->with([Wilayah::RELASI_LELUHUR])
            ->where('level', 'rt')
            ->orderBy('path');
        if ($ids !== null) {
            $query->whereIn('id', $ids);
        }

        return $query->get()
            ->mapWithKeys(fn (Wilayah $w): array => [
                $w->id => "{$w->nama} ({$w->rantaiIndukNama()})",
            ])
            ->all();
    }
}
