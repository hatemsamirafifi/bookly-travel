<?php

namespace App\Filament\Resources;

use App\Domains\Admin\Policies\BookingSupportRequestPolicy;
use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Filament\Resources\BookingSupportRequestResource\Pages;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class BookingSupportRequestResource extends Resource
{
    protected static ?string $model = BookingSupportRequest::class;

    protected static ?string $navigationIcon = 'heroicon-o-lifebuoy';

    protected static ?string $navigationGroup = 'Marketplace Operations';

    protected static ?string $recordTitleAttribute = 'reference';

    protected static bool $isGloballySearchable = false;

    protected static string|array $routeMiddleware = ['cache.headers:private;no_store'];

    public static function can(string $action, ?Model $record = null): bool
    {
        $user = Filament::auth()->user();
        if (! $user instanceof User) {
            return false;
        }
        $policy = app(BookingSupportRequestPolicy::class);

        return match ($action) {
            'viewAny' => $policy->viewAny($user),
            'view' => $record instanceof BookingSupportRequest ? $policy->view($user, $record) : $policy->viewAny($user),
            default => false,
        };
    }

    public static function authorizeHandler(): User
    {
        $user = Filament::auth()->user();
        $handler = $user instanceof User ? $user->fresh() : null;
        $policy = app(BookingSupportRequestPolicy::class);
        abort_unless($handler instanceof User && $policy->isEligibleHandler($handler), 403);

        return $handler;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('reference')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('booking.reference')->label('Booking')->searchable(),
                Tables\Columns\TextColumn::make('category')->badge(),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->color(fn (string $state): string => $state === 'open' ? 'warning' : 'gray'),
                Tables\Columns\TextColumn::make('assignee.name')->label('Assignee')->placeholder('Unassigned'),
                Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('resolved_at')->dateTime()->placeholder('—'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(['open' => 'Open', 'resolved' => 'Resolved']),
                Tables\Filters\SelectFilter::make('category')
                    ->options(array_combine(BookingSupportRequest::CATEGORIES, BookingSupportRequest::CATEGORIES)),
                Tables\Filters\SelectFilter::make('assigned_to_user_id')
                    ->label('Assignee')
                    ->options(function () {
                        $handlers = User::query()
                            ->where('role', 'admin')
                            ->where('status', 'active')
                            ->get()
                            ->filter(fn (User $u) => app(AdminAuthorizationService::class)->can($u, AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS))
                            ->mapWithKeys(fn (User $u) => [$u->id => $u->name])
                            ->toArray();

                        return ['' => 'Unassigned'] + $handlers;
                    })
                    ->query(function ($query, array $data) {
                        if (($data['value'] ?? null) === '') {
                            return $query->whereNull('assigned_to_user_id');
                        }
                        if ($data['value'] !== null) {
                            return $query->where('assigned_to_user_id', $data['value']);
                        }

                        return $query;
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->actions([
                Tables\Actions\ViewAction::make()->label('View'),
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\TextEntry::make('reference'),
                Infolists\Components\TextEntry::make('booking.reference')->label('Booking reference'),
                Infolists\Components\TextEntry::make('category')->badge(),
                Infolists\Components\TextEntry::make('status')->badge(),
                Infolists\Components\TextEntry::make('request_body')->label('Request')->columnSpanFull(),
                Infolists\Components\TextEntry::make('resolution_body')->label('Resolution')->placeholder('Pending')->columnSpanFull(),
                Infolists\Components\TextEntry::make('followUpOf.reference')->label('Follow-up of')->placeholder('—'),
                Infolists\Components\TextEntry::make('assignee.name')->label('Assignee')->placeholder('Unassigned'),
                Infolists\Components\TextEntry::make('assigned_at')->dateTime()->placeholder('—'),
                Infolists\Components\TextEntry::make('resolver.name')->label('Resolved by')->placeholder('—'),
                Infolists\Components\TextEntry::make('resolved_at')->dateTime()->placeholder('—'),
                Infolists\Components\TextEntry::make('version'),
                Infolists\Components\TextEntry::make('created_at')->dateTime(),
            ])
            ->columns(2);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBookingSupportRequests::route('/'),
            'view' => Pages\ViewBookingSupportRequest::route('/{record}'),
        ];
    }

    public static function eligibleHandlers()
    {
        return User::query()
            ->where('role', 'admin')
            ->where('status', 'active')
            ->get()
            ->filter(fn (User $u) => app(AdminAuthorizationService::class)->can($u, AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS));
    }
}
