<?php

namespace App\Filament\Resources\ProjectInvoiceResource\Pages;

use App\Filament\Resources\ProjectInvoiceResource;
use App\Models\ProjectInvoice;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListProjectInvoices extends ListRecords
{
    protected static string $resource = ProjectInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('+ Buat Invoice Project'),
        ];
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('Semua'),
            'unpaid' => Tab::make('Belum Lunas')
                ->badge(fn (): int => ProjectInvoice::query()->where('status', 'unpaid')->count())
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'unpaid')),
            'partial' => Tab::make('DP / Sebagian')
                ->badge(fn (): int => ProjectInvoice::query()->where('status', 'partial')->count())
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'partial')),
            'paid' => Tab::make('Lunas')
                ->badge(fn (): int => ProjectInvoice::query()->where('status', 'paid')->count())
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'paid')),
            'draft' => Tab::make('Draft')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'draft')),
        ];
    }
}
