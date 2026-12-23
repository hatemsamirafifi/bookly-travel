<?php

namespace App\Filament\Resources\AdminRoleResource\Pages;

use App\Domains\Admin\Models\AdminRole;
use App\Domains\Admin\Services\GovernanceAuditService;
use App\Filament\Resources\AdminRoleResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditAdminRole extends EditRecord
{
    protected static string $resource = AdminRoleResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['permissions'] = array_keys(array_filter(
            $this->getRecord()->permissions ?? [],
        ));

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): AdminRole {
            $lockedRole = AdminRole::query()->lockForUpdate()->findOrFail($record->getKey());
            $before = $lockedRole->withoutRelations()->toArray();

            $changes = array_filter([
                'name' => $data['name'] ?? null,
                'description' => $data['description'] ?? null,
            ], fn ($value): bool => $value !== null && $value !== '');

            $lockedRole->fill($changes);

            if (! $lockedRole->is_system) {
                $permissions = array_fill_keys(
                    array_map(fn ($flag): string => (string) $flag, (array) ($data['permissions'] ?? [])),
                    true,
                );
                AdminRoleResource::authorizeBookingMessageReportGrantChange($lockedRole, $data['slug'], $permissions);
                AdminRoleResource::authorizeBookingSupportGrantChange($lockedRole, $data['slug'], $permissions);

                $lockedRole->slug = $data['slug'];
                $lockedRole->permissions = $permissions;
            }

            $lockedRole->save();

            $fresh = $lockedRole->fresh()?->withoutRelations();
            app(GovernanceAuditService::class)->log(
                auth()->user(),
                'admin_role.update',
                $lockedRole,
                $before,
                $fresh?->toArray(),
            );

            return $fresh ?? $lockedRole;
        });
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()->visible(fn (AdminRole $record): bool => ! $record->is_system),
        ];
    }
}
