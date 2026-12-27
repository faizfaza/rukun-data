<?php

namespace App\Filament\Concerns;

use App\Filament\Resources\ValidasiPerubahanResource;
use App\Models\Anggota;
use App\Models\Keluarga;
use App\Models\ValidasiPerubahan;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/** Memberi tahu di atas halaman KK/anggota bahwa masih ada pengajuan yang menunggu. */
trait MenampilkanPengajuan
{
    public function getSubheading(): string|Htmlable|null
    {
        $record = $this->getRecord();
        $keluarga = $record instanceof Anggota ? $record->keluarga : $record;
        $tiket = $keluarga instanceof Keluarga ? $keluarga->pengajuanMenunggu() : collect();
        if ($tiket->isEmpty()) {
            return parent::getSubheading();
        }

        $baris = $tiket->take(5)->map(fn (ValidasiPerubahan $t): string => '<li>Tiket #'.$t->id.': '.e($t->ringkasan)
            .' <strong>'.e(ValidasiPerubahan::labelStatus($t->status)).'</strong></li>')->implode('');
        $sisa = $tiket->count() > 5 ? '<li>dan '.($tiket->count() - 5).' lainnya</li>' : '';

        return new HtmlString('<div style="border:1px solid var(--rd-warning-border);background:var(--rd-warning-soft);border-radius:8px;padding:12px 16px;font-size:12px;line-height:18px">'
            .'<strong style="color:var(--rd-warning);font-size:14px;line-height:22px">'.$tiket->count().' pengajuan masih menunggu persetujuan</strong>'
            .'<ul style="margin:4px 0;padding-left:16px;list-style:disc">'.$baris.$sisa.'</ul>'
            .'Data di halaman ini belum memuat perubahan tersebut. '
            .'<a href="'.e(ValidasiPerubahanResource::getUrl('index')).'" style="font-weight:600;text-decoration:underline">Lihat atau batalkan pengajuan</a></div>');
    }
}
