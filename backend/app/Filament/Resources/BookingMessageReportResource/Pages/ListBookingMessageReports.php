<?php

namespace App\Filament\Resources\BookingMessageReportResource\Pages;

use App\Filament\Resources\BookingMessageReportResource;
use Filament\Resources\Pages\ListRecords;

class ListBookingMessageReports extends ListRecords
{
    protected static string $resource = BookingMessageReportResource::class;

    public function boot(): void
    {
        BookingMessageReportResource::authorizeReviewer();
    }
}
