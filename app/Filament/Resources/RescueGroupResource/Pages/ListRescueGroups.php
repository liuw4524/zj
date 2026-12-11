<?php

namespace App\Filament\Resources\RescueGroupResource\Pages;

use App\Filament\Resources\RescueGroupResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListRescueGroups extends ListRecords
{
    protected static string $resource = RescueGroupResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('增加'),
        ];
    }
}
