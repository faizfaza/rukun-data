<?php

namespace App\Filament\Resources;

use App\Filament\Pages\JelajahWilayah;
use App\Filament\Resources\AnggotaResource\Pages;
use App\Filament\Schemas\Profil;
use App\Models\Anggota;
use App\Models\RefAgama;
use App\Models\RefHubungan;
use App\Models\RefPekerjaan;
use App\Models\RefPendidikan;
use App\Support\AturanKeluarga;
use App\Support\SensitiveData;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

// PRD F5/F7: profil individu + pencarian NIK persis. Entri anggota hanya
// lewat halaman Keluarga (F4), sehingga resource ini tanpa halaman create.
class AnggotaResource extends Resource
{
    protected static ?string $model = Anggota::class;

    // Slug tanpa "s": /admin/anggota, bukan /admin/anggotas.
    protected static ?string $slug = 'anggota';

    protected static ?string $navigationLabel = 'Anggota';

    // Fase 3.6: daftar datar anggota tidak boleh ada; halaman view/edit tetap
    // dipakai dari tree (Keluarga → anggota).
    protected static bool $shouldRegisterNavigation = false;

    protected static string|\UnitEnum|null $navigationGroup = 'Pendataan';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Identitas')->schema([
                KeluargaResource::nomorTersamar(TextInput::make('nik')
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
                    ->formatStateUsing(fn (?string $state, ?Anggota $record = null): ?string => $state ?? $record?->nikTampil())
                    ->live(onBlur: true)
                    ->afterStateUpdated(self::isiOtomatis('nik'))
                    ->afterStateUpdated(KeluargaResource::periksaUmurSaatDiisi())
                    ->afterStateUpdated(KeluargaResource::periksaSaatDiisi())
                    ->rule(fn (Get $get, ?Anggota $record = null): \Closure => KeluargaResource::nikBelumTerdaftar($get, $record, null))),
                TextInput::make('nama_lengkap')
                    ->label('Nama lengkap')
                    ->required()
                    ->maxLength(100)
                    ->formatStateUsing(fn (?string $state, ?Anggota $record = null): ?string => $state ?? $record?->nama_lengkap)
                    ->live(onBlur: true)
                    ->dehydrateStateUsing(fn (?string $state): string => Str::squish((string) $state)),
                Select::make('jenis_kelamin')
                    ->label('Jenis kelamin')
                    ->options(fn (Get $get, mixed $state): array => KeluargaResource::pilihanUmur('jenis_kelamin', ['L' => 'Laki-laki', 'P' => 'Perempuan'], $get, $state))
                    ->required()
                    ->live()
                    ->afterStateUpdated(KeluargaResource::periksaUmurSaatDiisi()),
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
                    ->afterStateUpdated(KeluargaResource::periksaUmurSaatDiisi())
                    ->helperText(fn (?string $state): ?string => KeluargaResource::teksUmur($state)),
                Select::make('status_kependudukan')
                    ->label('Status kependudukan')
                    ->options([
                        'menetap' => 'Menetap (Aktif)',
                        'pindah' => 'Pindah',
                        'meninggal' => 'Meninggal Dunia',
                    ])
                    ->default('menetap')
                    ->live(),
                Profil::tanggalMeninggal(),
                KeluargaResource::setelahTanggalLahir(Select::make('id_hubungan')
                    ->label('Hubungan')
                    ->options(fn (Get $get, mixed $state): array => KeluargaResource::pilihanUmur('id_hubungan', RefHubungan::orderBy('id')->pluck('nama', 'id')->all(), $get, $state))
                    ->required()
                    ->live()
                    ->afterStateUpdated(self::isiOtomatis('id_hubungan'))
                    ->afterStateUpdated(KeluargaResource::periksaUmurSaatDiisi())),
                KeluargaResource::setelahTanggalLahir(Select::make('status_kawin')->live()
                    ->label('Status kawin')
                    ->options(fn (Get $get, mixed $state): array => KeluargaResource::pilihanUmur('status_kawin', ['belum_kawin' => 'Belum kawin', 'kawin' => 'Kawin', 'cerai_hidup' => 'Cerai hidup', 'cerai_mati' => 'Cerai mati'], $get, $state))
                    ->required()
                    ->afterStateUpdated(self::isiOtomatis('status_kawin'))
                    ->afterStateUpdated(KeluargaResource::periksaUmurSaatDiisi())),
                Select::make('id_agama')
                    ->label('Agama')
                    ->options(RefAgama::orderBy('id')->pluck('nama', 'id'))
                    ->required(),
                KeluargaResource::setelahTanggalLahir(Select::make('id_pendidikan')
                    ->label('Pendidikan')
                    ->options(fn (Get $get, mixed $state): array => KeluargaResource::pilihanUmur('id_pendidikan', AturanKeluarga::namaPendidikan(), $get, $state))
                    ->required()
                    ->live()
                    ->afterStateUpdated(KeluargaResource::periksaUmurSaatDiisi())),
                KeluargaResource::setelahTanggalLahir(Select::make('id_pekerjaan')
                    ->label('Pekerjaan')
                    ->options(fn (Get $get, mixed $state): array => KeluargaResource::pilihanUmur('id_pekerjaan', AturanKeluarga::namaPekerjaan(), $get, $state))
                    ->required()
                    ->live()
                    ->afterStateUpdated(KeluargaResource::periksaUmurSaatDiisi())),
                TextInput::make('penghasilan_bulanan')
                    ->label('Penghasilan/bulan (Rp)')
                    ->live(onBlur: true)
                    ->afterStateUpdated(KeluargaResource::periksaUmurSaatDiisi())
                    ->disabled($belumBekerja = fn (Get $get, mixed $state): bool => blank($state) && (blank($get('tanggal_lahir')) || KeluargaResource::pilihanUmur('penghasilan_bulanan', ['1' => ''], $get, null) === []))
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
            ])->columns(3),
        ]);
    }

    /**
     * Anggota lain dari database, orang ini dari isian formulir.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function barisFormulir(Get $get, Anggota $record): array
    {
        $rows = Anggota::barisAturan($record->id_keluarga);
        foreach (['nik', 'nama_lengkap', 'tanggal_lahir', 'jenis_kelamin', 'status_kependudukan', 'status_kawin', 'id_agama', 'id_pendidikan', 'id_pekerjaan', 'id_hubungan', 'nama_ayah', 'nama_ibu', 'profil'] as $k) {
            $rows[$record->id][$k] = $get($k);
        }

        return $rows;
    }

    /** Isian otomatis dari anggota lain di KK yang sama; hanya mengisi formulir ini. */
    private static function isiOtomatis(string $kolom): \Closure
    {
        return function (Get $get, Set $set, mixed $old, ?Anggota $record) use ($kolom): void {
            if ($record === null) {
                return;
            }

            $rows = self::barisFormulir($get, $record);
            foreach (AturanKeluarga::isianOtomatis($rows, $record->id, $kolom, $old, KeluargaResource::acuanIsianOtomatis()) as $path => $nilai) {
                if (Str::before($path, '.') === (string) $record->id) {
                    $set(Str::after($path, '.'), $nilai);
                }
            }
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nama_lengkap')
                    ->label('Nama'),
                TextColumn::make('nik_masked')
                    ->label('NIK')
                    // DESIGN.md §7.2: ikon gembok menandai kolom tersamarkan.
                    ->icon('heroicon-m-lock-closed')
                    ->iconColor('gray')
                    ->getStateUsing(fn (Anggota $record): ?string => $record->nik_masked),
                TextColumn::make('status_kependudukan')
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
                        default => 'Menetap',
                    }),
                TextColumn::make('hubungan.nama')
                    ->label('Hubungan'),
                TextColumn::make('pendidikan.nama')
                    ->label('Pendidikan'),
                TextColumn::make('pekerjaan.nama')
                    ->label('Pekerjaan'),
                TextColumn::make('keluarga.wilayah.nama')
                    ->label('RT'),
                TextColumn::make('umur')
                    ->label('Umur')
                    ->getStateUsing(fn (Anggota $record): ?int => $record->tanggal_lahir?->diffInYears(now())),
            ])
            // DESIGN.md §8: baris selang seling sangat tipis.
            ->striped()
            ->stackedOnMobile()
            // Kotak cari: nama (indeks butir) atau NIK persis.
            ->searchable()
            ->searchPlaceholder('Cari nama atau NIK')
            ->searchUsing(fn (Builder $query, string $search): Builder => static::applyPencarian($query, $search))
            // DESIGN.md §9.4: keadaan kosong mengajak bertindak.
            ->emptyStateHeading('Belum ada data anggota')
            ->emptyStateDescription('Anggota ditambahkan lewat halaman Keluarga.')
            ->filters([
                Filter::make('nik')
                    ->form([TextInput::make('nik')->label('NIK persis')->length(16)->helperText('Masukkan nomor lengkap 16 digit.')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['nik'] ?? null),
                        fn (Builder $query): Builder => $query->where(
                            'nik_hash',
                            SensitiveData::hash(SensitiveData::digits($data['nik']))
                        ),
                    )),
                TrashedFilter::make(),
            ])
            ->actions([
                ViewAction::make(),
                EditAction::make()
                    ->disabled(fn (Anggota $record): bool => (bool) $record->keluarga?->isLocked() && ! (bool) auth()->user()?->isSuperadmin()),
                DeleteAction::make()
                    ->disabled(fn (Anggota $record): bool => (bool) $record->keluarga?->isLocked() && ! (bool) auth()->user()?->isSuperadmin()),
                RestoreAction::make(),
            ])
            ->bulkActions([DeleteBulkAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'view' => Pages\ViewAnggota::route('/{record}'),
            'edit' => Pages\EditAnggota::route('/{record}/edit'),
        ];
    }

    // Tidak ada halaman index (daftar datar anggota dihapus); tautan "kembali"
    // pada tata letak halaman diarahkan ke Jelajah Wilayah.
    public static function getIndexUrl(array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false): string
    {
        return JelajahWilayah::getUrl();
    }

    // Nama dicari lewat indeks butir (semua kata harus cocok), NIK lewat hash
    // persis. Nama tidak pernah dibandingkan dalam bentuk terbaca.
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
                $query->orWhere('nik_hash', SensitiveData::hash($digits));
            }

            if ($tokens !== []) {
                $query->orWhere(function (Builder $query) use ($tokens): void {
                    foreach ($tokens as $token) {
                        $query->where('nama_tokens', 'like', '%'.$token.'%');
                    }
                });
            }
        });
    }
}
