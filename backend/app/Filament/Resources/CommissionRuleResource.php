<?php

namespace App\Filament\Resources;

use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Services\CommissionRuleService;
use App\Filament\Resources\CommissionRuleResource\Pages;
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
 * Commission rule lifecycle resource (Spec 028, F8).
 *
 * Read requires `view_finances` (no `view_all_analytics` bypass). Mutations are
 * routed through CommissionRuleService and gated on `manage_commission_rules`;
 * there is no direct edit or delete.
 */
class CommissionRuleResource extends Resource
{
    protected static ?string $model = CommissionRule::class;

    protected static ?string $navigationIcon = 'heroicon-o-percent-badge';

    protected static ?string $navigationGroup = 'Finance';

    protected static ?string $navigationLabel = 'Commission Rules';

    protected static ?string $pluralLabel = 'Commission Rules';

    protected static ?string $slug = 'commission-rules';

    protected static ?string $recordTitleAttribute = 'rule_code';

    protected static ?int $navigationSort = 4;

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

    public static function canManageRules(?User $user): bool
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
        return self::canManageRules(auth()->user());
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
                Tables\Columns\TextColumn::make('rule_code')
                    ->label('Rule Code')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('version')
                    ->label('Version')
                    ->sortable(),
                Tables\Columns\TextColumn::make('scope_type')
                    ->label('Scope')
                    ->badge(),
                Tables\Columns\TextColumn::make('rate_bps')
                    ->label('Rate (bps)')
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->colors([
                        'gray' => fn ($state): bool => $state === CommissionRule::STATUS_DRAFT,
                        'warning' => fn ($state): bool => in_array($state, [
                            CommissionRule::STATUS_PENDING_APPROVAL,
                            CommissionRule::STATUS_REJECTED,
                        ], true),
                        'success' => fn ($state): bool => $state === CommissionRule::STATUS_ACTIVE,
                        'danger' => fn ($state): bool => $state === CommissionRule::STATUS_SUPERSEDED,
                    ]),
                Tables\Columns\TextColumn::make('effective_from')
                    ->label('Effective From')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),
                Tables\Columns\TextColumn::make('effective_until')
                    ->label('Effective Until')
                    ->dateTime('M j, Y H:i')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('reason')
                    ->label('Reason')
                    ->limit(48)
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(array_combine(CommissionRule::STATUSES, CommissionRule::STATUSES)),
                Tables\Filters\SelectFilter::make('scope_type')
                    ->label('Scope')
                    ->options(array_combine(CommissionRule::SCOPE_TYPES, CommissionRule::SCOPE_TYPES)),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\Action::make('activate')
                    ->label('Activate')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Activate Commission Rule')
                    ->modalDescription('Activates this rule for prospective bookings only. Audit log entry is recorded.')
                    ->visible(fn (CommissionRule $record): bool => self::canManageRules(auth()->user())
                        && in_array($record->status, [
                            CommissionRule::STATUS_DRAFT,
                            CommissionRule::STATUS_PENDING_APPROVAL,
                        ], true))
                    ->action(function (CommissionRule $record): void {
                        /** @var User $actor */
                        $actor = auth()->user();
                        app(CommissionRuleService::class)->activateRule($actor, $record);
                        Notification::make()->title('Commission rule activated')->success()->send();
                    }),
                Tables\Actions\Action::make('supersede')
                    ->label('Supersede')
                    ->icon('heroicon-o-archive-box')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Supersede Commission Rule')
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(500),
                    ])
                    ->visible(fn (CommissionRule $record): bool => self::canManageRules(auth()->user())
                        && $record->status === CommissionRule::STATUS_ACTIVE)
                    ->action(function (CommissionRule $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();
                        app(CommissionRuleService::class)->supersedeRule(
                            $actor,
                            $record,
                            (string) $data['reason'],
                        );
                        Notification::make()->title('Commission rule superseded')->warning()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Reject Commission Rule')
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(500),
                    ])
                    ->visible(fn (CommissionRule $record): bool => self::canManageRules(auth()->user())
                        && in_array($record->status, [
                            CommissionRule::STATUS_DRAFT,
                            CommissionRule::STATUS_PENDING_APPROVAL,
                        ], true))
                    ->action(function (CommissionRule $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();
                        app(CommissionRuleService::class)->rejectRule(
                            $actor,
                            $record,
                            (string) $data['reason'],
                        );
                        Notification::make()->title('Commission rule rejected')->warning()->send();
                    }),
            ])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Commission Rule')
                    ->schema([
                        Infolists\Components\TextEntry::make('id')->label('ID'),
                        Infolists\Components\TextEntry::make('rule_code')->label('Rule Code'),
                        Infolists\Components\TextEntry::make('version')->label('Version'),
                        Infolists\Components\TextEntry::make('scope_type')->label('Scope')->badge(),
                        Infolists\Components\TextEntry::make('rate_bps')->label('Rate (bps)'),
                        Infolists\Components\TextEntry::make('commission_base_policy')->label('Commission Base Policy'),
                        Infolists\Components\TextEntry::make('partial_refund_policy')->label('Partial Refund Policy'),
                        Infolists\Components\TextEntry::make('status')->label('Status')->badge(),
                        Infolists\Components\TextEntry::make('effective_from')->label('Effective From')->dateTime(),
                        Infolists\Components\TextEntry::make('effective_until')->label('Effective Until')->dateTime()->placeholder('—'),
                        Infolists\Components\TextEntry::make('reason')->label('Reason')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('created_at')->label('Created At')->dateTime(),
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
            'index' => Pages\ListCommissionRules::route('/'),
            'create' => Pages\CreateCommissionRule::route('/create'),
            'view' => Pages\ViewCommissionRule::route('/{record}'),
        ];
    }
}
