<?php

namespace App\Filament\Resources\AnggotaResource\Pages;

use App\Filament\Pages\KonfirmasiPengajuan;
use App\Filament\Resources\AnggotaResource;
use App\Models\Anggota;
use App\Models\RefHubungan;
use App\Observers\AuditObserver;
use App\Support\AturanKeluarga;
use App\Support\SensitiveData;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EditAnggota extends EditRecord
{
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['nik'] = $this->record->nik;
        $data['nama_lengkap'] = $this->record->nama_lengkap;
        $data['nama_ayah'] = $this->record->nama_ayah;
        $data['nama_ibu'] = $this->record->nama_ibu;
        $data['penghasilan_bulanan'] = $this->record->penghasilan_bulanan;
        $data['profil'] = $this->record->profil;

        return $data;
    }

    protected static string $resource = AnggotaResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $record = $this->getRecord();

        // NIK berubah: pastikan hash baru belum dipakai baris lain (§8a).
        if (SensitiveData::digits($data['nik']) !== SensitiveData::digits($record->nik ?? '')) {
            $duplikat = Anggota::where(
                'nik_hash',
                SensitiveData::hash(SensitiveData::digits($data['nik']))
            )->withTrashed()->whereKeyNot($record->getKey())->first();

            if ($duplikat !== null) {
                throw ValidationException::withMessages([
                    'data.nik' => 'NIK sudah terdaftar pada data lain.',
                ]);
            }
        }

        // Tepat satu kepala: hitung saudara serumah di luar baris ini.
        if ((int) ($data['id_hubungan'] ?? 0) === RefHubungan::KEPALA) {
            $kepalaLain = Anggota::withoutGlobalScopes()
                ->where('id_keluarga', $record->id_keluarga)
                ->whereKeyNot($record->getKey())
                ->where('id_hubungan', RefHubungan::KEPALA)
                ->exists();

            if ($kepalaLain) {
                throw ValidationException::withMessages([
                    'data.id_hubungan' => 'Keluarga ini sudah memiliki kepala keluarga.',
                ]);
            }
        } else {
            $kepalaTersisa = Anggota::withoutGlobalScopes()
                ->where('id_keluarga', $record->id_keluarga)
                ->whereKeyNot($record->getKey())
                ->where('id_hubungan', RefHubungan::KEPALA)
                ->exists();

            if (! $kepalaTersisa) {
                throw ValidationException::withMessages([
                    'data.id_hubungan' => 'Keluarga harus memiliki tepat satu kepala keluarga.',
                ]);
            }
        }

        $this->pastikanAturan($data);

        return $data;
    }

    /**
     * Aturan antaranggota, dilihat dari satu orang. Kesalahan pada anggota lain
     * hanya ditahan bila baru muncul karena perubahan ini.
     *
     * @param  array<string, mixed>  $data
     */
    private function pastikanAturan(array $data): void
    {
        $id = $this->getRecord()->getKey();
        $sebelum = Anggota::barisAturan($this->getRecord()->id_keluarga);
        $sesudah = $sebelum;
        $sesudah[$id] = array_merge($sesudah[$id] ?? [], $data);

        $galat = [];
        foreach (array_diff_assoc(AturanKeluarga::periksa($sesudah), AturanKeluarga::periksa($sebelum)) as $path => $pesan) {
            $galat['data.'.Str::after($path, '.')] = Str::before($path, '.') === (string) $id
                ? $pesan
                : ($sesudah[(int) Str::before($path, '.')]['nama_lengkap'] ?? 'Anggota lain').': '.$pesan;
        }

        if ($galat !== []) {
            throw ValidationException::withMessages($galat);
        }
    }

    protected function getRedirectUrl(): ?string
    {
        $ticketIds = AuditObserver::popLastCreatedTicketIds();

        if ($ticketIds !== []) {
            return KonfirmasiPengajuan::urlForTickets($ticketIds);
        }

        return parent::getRedirectUrl();
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()->successRedirectUrl(function (): ?string {
                $ticketIds = AuditObserver::popLastCreatedTicketIds();

                return $ticketIds !== [] ? KonfirmasiPengajuan::urlForTickets($ticketIds) : null;
            }),
        ];
    }
}
