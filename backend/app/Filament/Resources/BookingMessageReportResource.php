<?php

namespace App\Filament\Resources;

use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Booking\Models\BookingMessageReport;
use App\Filament\Resources\BookingMessageReportResource\Pages;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class BookingMessageReportResource extends Resource
{
    protected static ?string $model = BookingMessageReport::class;

    protected static ?string $navigationIcon = 'heroicon-o-flag';

    protected static ?string $navigationGroup = 'Marketplace Operations';

    protected static ?string $recordTitleAttribute = 'id';

    protected static bool $isGloballySearchable = false;

    protected static string|array $routeMiddleware = ['cache.headers:private;no_store'];

    public static function can(string $action, ?Model $record = null): bool
    {
        return in_array($action, ['viewAny', 'view'], true)
            && static::hasReviewPermission(Filament::auth()->user());
    }

    public static function authorizeReviewer(): User
    {
        $user = Filament::auth()->user();
        $reviewer = $user instanceof User ? $user->fresh() : null;

        abort_unless(static::hasReviewPermission($reviewer), 403);

        return $reviewer;
    }

    private static function hasReviewPermission(mixed $user): bool
    {
        return $user instanceof User
            && $user->status === 'active'
            && app(AdminAuthorizationService::class)->can($user, AdminAuthorizationService::REVIEW_BOOKING_MESSAGE_REPORTS);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->label('Report ID')->sortable(),
                Tables\Columns\TextColumn::make('reporter_type')->label('Reported by')->badge(),
                Tables\Columns\TextColumn::make('reason')->badge(),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->color(fn (string $state): string => $state === 'open' ? 'warning' : 'gray'),
                Tables\Columns\TextColumn::make('created_at')->label('Reported at')->dateTime()->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(['open' => 'Open', 'resolved' => 'Resolved']),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->label('Review report'),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                TextEntry::make('reporter_type')->label('Reported by')->badge(),
                TextEntry::make('reason')->badge(),
                TextEntry::make('status')->badge(),
                TextEntry::make('created_at')->label('Reported at')->dateTime(),
                TextEntry::make('resolution')->placeholder('Pending review'),
                TextEntry::make('reviewed_at')->dateTime()->placeholder('Pending review'),
            ])
            ->columns(2);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBookingMessageReports::route('/'),
            'view' => Pages\ViewBookingMessageReport::route('/{record}'),
        ];
    }
}
