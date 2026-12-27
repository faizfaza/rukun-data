<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\MemoizesDetailItems;
use App\Models\Anggota;
use App\Support\WilayahScope;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;

// PRD F11/§10: komposisi jenis kelamin dari kolom enum (tanpa dekripsi).
// DESIGN.md §7.5: warna tetap, jumlah ditulis di keterangan grafik.
class JenisKelaminChart extends ChartWidget
{
    use MemoizesDetailItems;

    protected static ?int $sort = 3;

    protected static bool $isLazy = false;

    protected ?string $maxHeight = '16rem';

    protected ?string $heading = 'Komposisi Jenis Kelamin';

    protected string $view = 'filament.widgets.interactive-chart';

    public function getDetailType(): string
    {
        return 'jenis_kelamin';
    }

    public function getDetailUnit(): string
    {
        return 'warga';
    }

    /**
     * @return list<array{key: string, label: string, count: int, color: string}>
     */
    protected function hitungDetailItems(): array
    {
        $rows = Anggota::resmi()->menetap()
            ->selectRaw('jenis_kelamin, COUNT(*) as total')
            ->groupBy('jenis_kelamin')
            ->pluck('total', 'jenis_kelamin');

        return [
            ['key' => 'L', 'label' => 'Laki-laki', 'count' => (int) ($rows['L'] ?? 0), 'color' => '#0b4a7d'],
            ['key' => 'P', 'label' => 'Perempuan', 'count' => (int) ($rows['P'] ?? 0), 'color' => '#f59e0b'],
        ];
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    protected function getData(): array
    {
        $items = $this->getDetailItems();

        return [
            'datasets' => [[
                'label' => 'Anggota',
                'data' => array_column($items, 'count'),
                'backgroundColor' => array_column($items, 'color'),
            ]],
            'labels' => array_map(fn (array $item): string => "{$item['label']} ({$item['count']})", $items),
        ];
    }

    public function getHeading(): string|Htmlable|null
    {
        return 'Komposisi Jenis Kelamin';
    }

    public function getDescription(): string|Htmlable|null
    {
        return 'Perbandingan warga laki-laki dan perempuan';
    }

    protected function getOptions(): array
    {
        return [
            'cutout' => '68%',
            'plugins' => [
                'legend' => [
                    'position' => 'bottom',
                    'labels' => [
                        'color' => '#445451',
                        'boxWidth' => 10,
                        'boxHeight' => 10,
                        'usePointStyle' => true,
                        'padding' => 16,
                        'font' => ['size' => 12, 'weight' => '600'],
                    ],
                ],
            ],
        ];
    }
}
