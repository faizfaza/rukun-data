<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ValidasiPerubahanResource;
use App\Support\WilayahScope;
use Filament\Actions\Action;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    protected string $view = 'filament.pages.dashboard';

    public function getSubheading(): ?string
    {
        return WilayahScope::label(auth()->user());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('kelolaWarga')
                ->label('Kelola Warga')
                ->url(JelajahWilayah::getUrl()),
            Action::make('validasi')
                ->label('Validasi')
                ->color('gray')
                ->url(ValidasiPerubahanResource::getUrl('index')),
        ];
    }
}
