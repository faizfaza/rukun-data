<?php

namespace App\Filament\Resources\KeluargaResource\Pages;

use App\Filament\Pages\KonfirmasiPengajuan;
use App\Filament\Resources\KeluargaResource;
use App\Models\Anggota;
use App\Models\Keluarga;
use App\Models\RefHubungan;
use App\Models\ValidasiPerubahan;
use App\Observers\AuditObserver;
use App\Support\SensitiveData;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

// PRD §6: validasi No KK/NIK di awal (format, duplikat aktif, arsip untuk
// pemulihan), tepat satu kepala, lalu simpan satu transaksi. Filament
// membungkus pembuatan record + relasi dalam transaksi database.
class CreateKeluarga extends CreateRecord
{
    #[Locked]
    public ?int $wilayahKonteks = null;

    #[Locked]
    public ?int $asalKonteks = null;

    public function mount(): void
    {
        $this->wilayahKonteks = request()->integer('id_wilayah') ?: null;
        $this->asalKonteks = request()->integer('context') ?: null;
        parent::mount();
        $this->isiDariPengajuanGagal((int) request()->integer('perbaiki'));
    }

    /** Pengajuan KK yang ditolak dibuka lagi dengan isian lengkap, tinggal dibetulkan. */
    private function isiDariPengajuanGagal(int $idTiket): void
    {
        $tiket = $idTiket ? ValidasiPerubahan::find($idTiket) : null;
        if ($tiket === null || ! $tiket->bolehDiperbaikiOleh(auth()->user())) {
            return;
        }

        $lama = Keluarga::withoutGlobalScopes()->withTrashed()->with(['ekonomi', 'aset'])->findOrFail($tiket->id_record);
        $isi = fn (array $kolom): \Closure => fn (Model $m): array => collect($kolom)->mapWithKeys(fn (string $k): array => [$k => $m->{$k}])->all();
        $kunci = fn (\Illuminate\Support\Collection $baris): array => $baris->mapWithKeys(fn (array $b): array => [(string) Str::uuid() => $b])->all();

        $anggota = Anggota::withoutGlobalScopes()->withTrashed()->where('id_keluarga', $lama->id)->orderBy('id')->get()->map(fn (Anggota $a): array => [
            ...$isi(['nik', 'nama_lengkap', 'status_kependudukan', 'tempat_lahir', 'jenis_kelamin', 'status_kawin', 'id_agama', 'id_pendidikan', 'id_pekerjaan', 'id_hubungan', 'nama_ayah', 'nama_ibu', 'penghasilan_bulanan'])($a),
            'tanggal_lahir' => $a->tanggal_lahir?->format('Y-m-d'),
            'profil' => $a->profil ?? [],
        ]);

        $this->data = array_merge($this->data ?? [], [
            'no_kk' => $lama->no_kk,
            'alamat' => $lama->alamat,
            'alamat_ktp' => $lama->alamat_ktp,
            'ktp_sama_domisili' => $lama->alamat_ktp === $lama->alamat,
            'kode_pos' => $lama->kode_pos,
            'anggota' => $kunci($anggota),
            'ekonomi' => $kunci($lama->ekonomi->map($isi(['tahun_data', 'kategori_ekonomi']))),
            'aset' => $kunci($lama->aset->map($isi(['jenis_aset', 'keterangan']))),
        ]);
        $this->alasanPenolakan = (string) ($tiket->catatan_desa ?: $tiket->catatan_rw);
    }

    #[Locked]
    public string $alasanPenolakan = '';

    public function getSubheading(): ?string
    {
        return $this->alasanPenolakan !== '' ? 'Alasan penolakan sebelumnya: '.$this->alasanPenolakan : parent::getSubheading();
    }

    protected static string $resource = KeluargaResource::class;

    // DESIGN.md §7.3.5/§9.2: tombol simpan bernama "Simpan keluarga".
    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Simpan keluarga');
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $target = $this->wilayahKonteks;
        if ($target && ! empty($data['id_wilayah']) && (int) $data['id_wilayah'] !== $target) {
            throw ValidationException::withMessages(['data.id_wilayah' => 'Wilayah harus sesuai konteks pembuatan keluarga.']);
        }
        $user = auth()->user();
        if (empty($data['id_wilayah'])) {
            if ($user?->isAdminRt() && $user->id_wilayah) {
                $data['id_wilayah'] = $user->id_wilayah;
            } elseif ($this->wilayahKonteks) {
                $data['id_wilayah'] = $this->wilayahKonteks;
            }
        }

        $isSame = ($this->form->getRawState()['ktp_sama_domisili'] ?? false) || ! empty($data['ktp_sama_domisili']);

        if ($isSame || (empty($data['alamat_ktp']) && ! empty($data['alamat']))) {
            $data['alamat_ktp'] = $data['alamat'];
        }

        // Data repeater relasi tidak ikut getState(); dibaca dari raw state.
        $raw = $this->form->getRawState();

        $this->assertNoDuplicates($data['no_kk'], $raw['anggota'] ?? [], ((int) ($data['id_wilayah'] ?? 0)) ?: null);
        KeluargaResource::pastikanAturan($raw['anggota'] ?? []);

        return $data;
    }

    /**
     * @param  array<string, array<string, mixed>>  $anggotaRows
     */
    private function assertNoDuplicates(string $noKk, array $anggotaRows, ?int $idRt): void
    {
        if (($pesan = Keluarga::pesanNoKkBentrok($noKk, idRt: $idRt)) !== null) {
            throw ValidationException::withMessages(['data.no_kk' => $pesan]);
        }

        $kepala = 0;

        foreach ($anggotaRows as $kunci => $row) {
            if ((int) ($row['id_hubungan'] ?? 0) === RefHubungan::KEPALA) {
                $kepala++;
            }

            $nik = (string) ($row['nik'] ?? '');

            if ($nik === '' || ! preg_match('/^[0-9]{16}$/', SensitiveData::digits($nik))) {
                continue;
            }

            if (($pesan = Anggota::pesanNikBentrok($nik)) !== null) {
                throw ValidationException::withMessages(["data.anggota.{$kunci}.nik" => $pesan]);
            }
        }

        if ($kepala !== 1) {
            throw ValidationException::withMessages([
                'data.anggota' => 'Setiap keluarga harus memiliki tepat satu kepala keluarga.',
            ]);
        }
    }

    protected function getRedirectUrl(): string
    {
        $ticketIds = AuditObserver::popLastCreatedTicketIds();

        if ($ticketIds !== []) {
            return KonfirmasiPengajuan::urlForTickets($ticketIds);
        }

        return parent::getRedirectUrl();
    }
}
