<?php

namespace App\Filament\Resources\KeluargaResource\Pages;

use App\Filament\Concerns\MenampilkanPengajuan;
use App\Filament\Pages\KonfirmasiPengajuan;
use App\Filament\Resources\KeluargaResource;
use App\Models\Anggota;
use App\Models\RefHubungan;
use App\Observers\AuditObserver;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EditKeluarga extends EditRecord
{
    use MenampilkanPengajuan;

    /** @var array{lama: int, baru: ?int}|null */
    private ?array $gantiKepala = null;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['no_kk'] = $this->record->noKkTampil();
        $data['alamat'] = $this->record->alamat;

        $isSame = blank($this->record->alamat_ktp) || $this->record->alamat_ktp === $this->record->alamat;
        $data['ktp_sama_domisili'] = $isSame;
        $data['alamat_ktp'] = $isSame ? $this->record->alamat : $this->record->alamat_ktp;

        return $data;
    }

    protected static string $resource = KeluargaResource::class;

    // DESIGN.md §9.2: nama tindakan konsisten, "Simpan keluarga".
    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label('Simpan keluarga');
    }

    // Diperiksa sebelum kartu anggota tersimpan, supaya masih bisa dibandingkan
    // dengan data lama di database.
    protected function afterValidate(): void
    {
        $rows = $this->form->getRawState()['anggota'] ?? [];
        $kepala = array_keys(array_filter($rows, fn (array $row): bool => (int) ($row['id_hubungan'] ?? 0) === RefHubungan::KEPALA));
        if (count($kepala) !== 1) {
            throw ValidationException::withMessages([
                'data.anggota' => 'Setiap keluarga harus memiliki tepat satu kepala keluarga.',
            ]);
        }

        KeluargaResource::pastikanAturan($rows, $this->record);
        $this->siapkanGantiKepala((string) $kepala[0]);
    }

    /**
     * Database hanya mengizinkan satu kepala per KK. Kepala lama dilepas dulu
     * supaya urutan penyimpanan kartu anggota tidak berpengaruh.
     */
    private function siapkanGantiKepala(string $kunciBaru): void
    {
        $lama = Anggota::where('id_keluarga', $this->record->id)->where('id_hubungan', RefHubungan::KEPALA)->value('id');
        $baru = Str::startsWith($kunciBaru, 'record-') ? (int) Str::after($kunciBaru, 'record-') : null;
        if ($lama === null || $lama === $baru) {
            return;
        }

        if ($baru === null && AuditObserver::perluPersetujuan($this->record->wilayah)) {
            throw ValidationException::withMessages([
                "data.anggota.{$kunciBaru}.id_hubungan" => 'Anggota baru belum bisa langsung menjadi Kepala Keluarga. Ajukan dulu sebagai anggota, lalu ganti kepalanya setelah disahkan Desa.',
            ]);
        }

        $this->gantiKepala = ['lama' => (int) $lama, 'baru' => $baru];
        DB::table('anggota')->where('id', $lama)->update(['kepala_lock' => null]);
    }

    protected function afterSave(): void
    {
        if ($this->gantiKepala === null) {
            return;
        }

        // Perubahannya masih menunggu: kepala lama tetap kepala yang sah.
        $lama = DB::table('anggota')->where('id', $this->gantiKepala['lama'])->first();
        if ($lama !== null && $lama->deleted_at === null && (int) $lama->id_hubungan === RefHubungan::KEPALA) {
            DB::table('anggota')->where('id', $lama->id)->update(['kepala_lock' => $lama->id_keluarga]);
        }
        AuditObserver::gabungkanTiketGantiKepala($this->gantiKepala['lama'], (int) $this->gantiKepala['baru']);
        $this->gantiKepala = null;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $isSame = ($this->form->getRawState()['ktp_sama_domisili'] ?? false) || ! empty($data['ktp_sama_domisili']);

        if ($isSame || (empty($data['alamat_ktp']) && ! empty($data['alamat']))) {
            $data['alamat_ktp'] = $data['alamat'];
        }

        return $data;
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
