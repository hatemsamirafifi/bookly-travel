<?php

namespace App\Filament\Resources;

use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Payment\Models\PartnerPerformanceTier;
use App\Domains\Payment\Services\CommissionRuleService;
use App\Filament\Resources\PartnerPerformanceTierResource\Pages;
use App\Models\User;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Prospective partner performance-tier resource (Spec 028, F8).
 *
 * Read requires `view_finances` (no `view_all_analytics` bypass). Mutations are
 * routed through CommissionRuleService and gated on `manage_commission_rules`;
 * there is no direct edit or delete.
 */
class PartnerPerformanceTierResource extends Resource
{
    protected static ?string $model = PartnerPerformanceTier::class;

    protected static ?string $navigationIcon = 'heroicon-o-trophy';

    protected static ?string $navigationGroup = 'Finance';

    protected static ?string $navigationLabel = 'Performance Tiers';

    protected static ?string $pluralLabel = 'Partner Performance Tiers';

    protected static ?string $slug = 'partner-performance-tiers';

    protected static ?string $recordTitleAttribute = 'tier_code';

    protected static ?int $navigationSort = 5;

    public static function canViewAny(): bool
    {
        return self::canViewFinancials(auth()->user());
    }

    public static function canViewFinancials(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return app(AdminAuthorizationService::class)->can($user, 'view_finances');
    }

    public static function canManageTiers(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return app(AdminAuthorizationService::class)->can(
            $user,
            AdminAuthorizationService::MANAGE_COMMISSION_RULES,
        );
    }

    public static function canView(Model $record): bool
    {
        return self::canViewAny();
    }

    public static function canCreate(): bool
    {
        return self::canManageTiers(auth()->user());
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),
                Tables\Columns\TextColumn::make('partner_id')
                    ->label('Partner')
                    ->sortable(),
                Tables\Columns\TextColumn::make('tier_code')
                    ->label('Tier')
                    ->badge()
                    ->searchable(),
                Tables\Columns\TextColumn::make('evaluation_period_start')
                    ->label('Evaluation Start')
                    ->dateTime('M j, Y H:i'),
                Tables\Columns\TextColumn::make('evaluation_period_end')
                    ->label('Evaluation End')
                    ->dateTime('M j, Y H:i'),
                Tables\Columns\TextColumn::make('effective_from')
                    ->label('Effective From')
                    ->dateTime('M j, Y H:i'),
                Tables\Columns\TextColumn::make('effective_until')
                    ->label('Effective Until')
                    ->dateTime('M j, Y H:i')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->colors([
                        'success' => fn ($state): bool => $state === PartnerPerformanceTier::STATUS_ACTIVE,
                        'warning' => fn ($state): bool => $state === PartnerPerformanceTier::STATUS_SUPERSEDED,
                        'danger' => fn ($state): bool => $state === PartnerPerformanceTier::STATUS_REVOKED,
                    ]),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(array_combine(PartnerPerformanceTier::STATUSES, PartnerPerformanceTier::STATUSES)),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\Action::make('supersede')
                    ->label('Supersede')
                    ->icon('heroicon-o-archive-box')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Supersede Performance Tier')
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(500),
                    ])
                    ->visible(fn (PartnerPerformanceTier $record): bool => self::canManageTiers(auth()->user())
                        && $record->status === PartnerPerformanceTier::STATUS_ACTIVE)
                    ->action(function (PartnerPerformanceTier $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();
                        app(CommissionRuleService::class)->supersedePerformanceTier(
                            $actor,
                            $record,
                            (string) $data['reason'],
                        );
                        Notification::make()->title('Performance tier superseded')->warning()->send();
                    }),
                Tables\Actions\Action::make('revoke')
                    ->label('Revoke')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Revoke Performance Tier')
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(500),
                    ])
                    ->visible(fn (PartnerPerformanceTier $record): bool => self::canManageTiers(auth()->user())
                        && $record->status === PartnerPerformanceTier::STATUS_ACTIVE)
                    ->action(function (PartnerPerformanceTier $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();
                        app(CommissionRuleService::class)->revokePerformanceTier(
                            $actor,
                            $record,
                            (string) $data['reason'],
                        );
                        Notification::make()->title('Performance tier revoked')->danger()->send();
                    }),
            ])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Performance Tier')
                    ->schema([
                        Infolists\Components\TextEntry::make('id')->label('ID'),
                        Infolists\Components\TextEntry::make('partner_id')->label('Partner'),
                        Infolists\Components\TextEntry::make('tier_code')->label('Tier')->badge(),
                        Infolists\Components\TextEntry::make('status')->label('Status')->badge(),
                        Infolists\Components\TextEntry::make('evaluation_period_start')->label('Evaluation Start')->dateTime(),
                        Infolists\Components\TextEntry::make('evaluation_period_end')->label('Evaluation End')->dateTime(),
                        Infolists\Components\TextEntry::make('effective_from')->label('Effective From')->dateTime(),
                        Infolists\Components\TextEntry::make('effective_until')->label('Effective Until')->dateTime()->placeholder('—'),
                        Infolists\Components\TextEntry::make('notes')->label('Notes')->placeholder('—')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('metrics_snapshot')
                            ->label('Metrics Snapshot')
                            ->formatStateUsing(fn ($state): string => is_array($state) ? (string) json_encode($state) : (string) $state)
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPartnerPerformanceTiers::route('/'),
            'create' => Pages\CreatePartnerPerformanceTier::route('/create'),
            'view' => Pages\ViewPartnerPerformanceTier::route('/{record}'),
        ];
    }
}
