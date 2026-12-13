<?php

namespace App\Filament\Resources\Lgus\Pages;

use App\Filament\Resources\Lgus\LguResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListLgus extends ListRecords
{
    protected static string $resource = LguResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
