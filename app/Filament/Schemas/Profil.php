<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\KeluargaResource;
use App\Support\AturanKeluarga;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

final class Profil
{
    public const FIELDS = [
        'status_sekolah' => 'Status sekolah', 'nama_sekolah' => 'Nama sekolah / perguruan tinggi',
        'jenjang_berjalan' => 'Jenjang yang sedang ditempuh', 'kelas_program' => 'Kelas / program studi',
        'lokasi_sekolah' => 'Lokasi institusi', 'tanggal_perkawinan' => 'Tanggal perkawinan',
        'tempat_perkawinan' => 'Tempat perkawinan', 'pencatatan_perkawinan' => 'Pencatatan perkawinan',
        'nomor_perkawinan' => 'Nomor akta / buku nikah', 'tanggal_perceraian' => 'Tanggal perceraian',
        'nomor_perceraian' => 'Nomor akta perceraian', 'kewarganegaraan' => 'Kewarganegaraan',
        'nomor_akta_lahir' => 'Nomor akta kelahiran', 'tanggal_meninggal' => 'Tanggal meninggal',
    ];

    public static function anggota(): array
    {
        $sections = [];
        foreach (['Pendidikan berjalan' => ['status_sekolah', 'nama_sekolah', 'jenjang_berjalan', 'kelas_program', 'lokasi_sekolah'],
            'Pencatatan perkawinan' => ['tanggal_perkawinan', 'tempat_perkawinan', 'pencatatan_perkawinan', 'nomor_perkawinan', 'tanggal_perceraian', 'nomor_perceraian'],
            'Administrasi kependudukan' => ['kewarganegaraan', 'nomor_akta_lahir']] as $title => $keys) {
            $fields = [];
            foreach ($keys as $key) {
                $field = str_starts_with($key, 'tanggal_') ? DatePicker::make('profil.'.$key)->maxDate(now()) : TextInput::make('profil.'.$key)->maxLength(200);
                if ($key === 'status_sekolah') {
                    $field = Select::make('profil.'.$key)->live()
                        ->options(fn (Get $get, mixed $state): array => KeluargaResource::pilihanUmur('profil.status_sekolah', ['belum_sekolah' => 'Belum sekolah', 'bersekolah' => 'Sedang bersekolah', 'tidak_bersekolah' => 'Tidak sedang bersekolah'], $get, $state));
                }
                if ($key === 'pencatatan_perkawinan') {
                    $field = Select::make('profil.'.$key)->options(['tercatat' => 'Tercatat', 'belum_tercatat' => 'Belum tercatat', 'tidak_diketahui' => 'Tidak diketahui']);
                }
                if (str_contains($key, 'perceraian')) {
                    $field->visible(fn (Get $get) => $get('status_kawin') === 'cerai_hidup');
                }
                if (in_array($key, ['nama_sekolah', 'jenjang_berjalan', 'kelas_program', 'lokasi_sekolah'], true)) {
                    $belumSekolah = fn (Get $get, mixed $state): bool => blank($state) && ! array_key_exists('bersekolah', KeluargaResource::pilihanUmur('profil.status_sekolah', ['bersekolah' => ''], $get, null));
                    $field->disabled($belumSekolah)->dehydrated()
                        ->extraAttributes(fn (Get $get, mixed $state): array => $belumSekolah($get, $state) ? ['style' => 'opacity: .5'] : []);
                }
                if (in_array($key, AturanKeluarga::KOLOM_PERKAWINAN, true)) {
                    $terkunci = fn (Get $get): bool => ! AturanKeluarga::pernahKawin($get('status_kawin'));
                    $field->disabled($terkunci)->dehydrated()
                        ->extraAttributes(fn (Get $get): array => $terkunci($get) ? ['style' => 'opacity: .5'] : []);
                }
                $fields[] = $field->label(self::FIELDS[$key])->nullable();
            }
            $sections[] = Section::make($title.' (opsional)')
                ->description(fn (Get $get): ?string => $title === 'Pencatatan perkawinan' && ! AturanKeluarga::pernahKawin($get('status_kawin'))
                    ? 'Terkunci. Bisa diisi setelah Status kawin dipilih selain Belum kawin.'
                    : null)
                ->schema($fields)
                ->columns(2)
                ->collapsible()
                ->collapsed($title === 'Pencatatan perkawinan'
                    ? fn (Get $get): bool => $get('status_kawin') !== 'cerai_hidup'
                    : true)
                ->columnSpanFull();
        }

        return $sections;
    }

    /** Muncul di samping Status kependudukan, hanya bila Meninggal Dunia. */
    public static function tanggalMeninggal(): DatePicker
    {
        return DatePicker::make('profil.tanggal_meninggal')
            ->label(self::FIELDS['tanggal_meninggal'])
            ->maxDate(now())
            ->helperText('Boleh dikosongkan bila belum diketahui.')
            ->visible(fn (Get $get): bool => $get('status_kependudukan') === 'meninggal');
    }

    public static function detail(): array
    {
        return [
            Section::make('Profil tambahan')
                ->schema(array_map(
                    fn ($key) => TextEntry::make('profil.'.$key)->label(self::FIELDS[$key])->placeholder('Belum diisi'),
                    array_keys(self::FIELDS),
                ))
                ->columns(3)
                ->collapsible()
                ->collapsed()
                ->columnSpanFull(),
        ];
    }

    public static function admin(): Section
    {
        return Section::make('Identitas Admin')->description('Opsional. Isi informasi yang diketahui. Data disimpan terenkripsi.')->schema([
            TextInput::make('identitas.nama_lengkap')->label('Nama lengkap identitas')->maxLength(100),
            TextInput::make('identitas.nik')
                ->label('NIK')
                ->placeholder('16 digit angka NIK')
                ->helperText('Format 16 digit angka (huruf otomatis ditolak).')
                ->nullable()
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
                ]),
            TextInput::make('identitas.kontak')
                ->label('Nomor kontak')
                ->tel()
                ->maxLength(20)
                ->extraInputAttributes([
                    'inputmode' => 'tel',
                    'maxlength' => '20',
                    'oninput' => "this.value = this.value.replace(/[^0-9+\\-\\s]/g, '').slice(0, 20)",
                ]),
            Textarea::make('identitas.alamat')->label('Alamat')->maxLength(500),
            TextInput::make('identitas.tempat_lahir')->label('Tempat lahir')->maxLength(100),
            DatePicker::make('identitas.tanggal_lahir')->label('Tanggal lahir')->maxDate(now()),
            Select::make('identitas.jenis_kelamin')->label('Jenis kelamin')->options(['L' => 'Laki-laki', 'P' => 'Perempuan']),
            TextInput::make('identitas.jabatan')->label('Jabatan / keterangan penugasan')->maxLength(200),
        ])->columns(2)->collapsible()->columnSpanFull();
    }
}
