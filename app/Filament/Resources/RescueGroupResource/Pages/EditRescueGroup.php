<?php

namespace App\Filament\Resources\RescueGroupResource\Pages;

use App\Filament\Resources\RescueGroupResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditRescueGroup extends EditRecord
{
    protected static string $resource = RescueGroupResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()->label('删除'),
        ];
    }
}
