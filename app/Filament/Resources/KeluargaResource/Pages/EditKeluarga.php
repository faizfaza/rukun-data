<?php

namespace App\Filament\Resources\KeluargaResource\Pages;

use App\Filament\Pages\KonfirmasiPengajuan;
use App\Filament\Resources\KeluargaResource;
use App\Models\RefHubungan;
use App\Observers\AuditObserver;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditKeluarga extends EditRecord
{
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['no_kk'] = $this->record->no_kk;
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
        KeluargaResource::pastikanAturan($this->form->getRawState()['anggota'] ?? [], $this->record);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $isSame = ($this->form->getRawState()['ktp_sama_domisili'] ?? false) || ! empty($data['ktp_sama_domisili']);

        if ($isSame || (empty($data['alamat_ktp']) && ! empty($data['alamat']))) {
            $data['alamat_ktp'] = $data['alamat'];
        }

        $kepala = 0;

        foreach ($this->form->getRawState()['anggota'] ?? [] as $row) {
            if ((int) ($row['id_hubungan'] ?? 0) === RefHubungan::KEPALA) {
                $kepala++;
            }
        }

        if ($kepala !== 1) {
            throw ValidationException::withMessages([
                'data.anggota' => 'Setiap keluarga harus memiliki tepat satu kepala keluarga.',
            ]);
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
