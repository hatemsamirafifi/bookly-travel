<?php

namespace App\Filament\Resources\BookingSupportRequestResource\Pages;

use App\Filament\Resources\BookingSupportRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListBookingSupportRequests extends ListRecords
{
    protected static string $resource = BookingSupportRequestResource::class;

    public function boot(): void
    {
        BookingSupportRequestResource::authorizeHandler();
    }
}
