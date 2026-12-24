<?php

namespace App\Filament\Resources\BookingSupportRequestResource\Pages;

use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Booking\Services\BookingSupportRequestService;
use App\Filament\Resources\BookingSupportRequestResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ViewBookingSupportRequest extends ViewRecord
{
    protected static string $resource = BookingSupportRequestResource::class;

    public function boot(): void
    {
        BookingSupportRequestResource::authorizeHandler();
    }

    protected function getHeaderActions(): array
    {
        $service = app(BookingSupportRequestService::class);
        $record = $this->getRecord();

        $assignableHandlers = BookingSupportRequestResource::eligibleHandlers()
            ->mapWithKeys(fn (User $u) => [$u->id => $u->name])
            ->toArray();

        $actions = [];

        // assign
        if ($record->status === BookingSupportRequest::STATUS_OPEN && $record->assigned_to_user_id === null) {
            $actions[] = Action::make('assign')
                ->label('Assign')
                ->visible(fn (): bool => $this->getRecord()->status === BookingSupportRequest::STATUS_OPEN && $this->getRecord()->assigned_to_user_id === null)
                ->form([
                    Forms\Components\Hidden::make('expected_version')->default((int) $record->version),
                    Select::make('assigned_to_user_id')
                        ->label('Assignee')
                        ->options($assignableHandlers)
                        ->required(),
                ])
                ->action(function (Action $action, array $data) use ($service, $record) {
                    $handler = BookingSupportRequestResource::authorizeHandler();
                    try {
                        $service->assign($handler, (int) $record->getKey(), (int) $data['assigned_to_user_id'], (int) ($data['expected_version'] ?? 0));
                    } catch (HttpException $e) {
                        if ($e->getStatusCode() === 409) {
                            Notification::make()->title('Conflict')->body($e->getMessage())->danger()->send();
                            $action->halt();

                            return;
                        }
                        throw $e;
                    } catch (ValidationException $e) {
                        throw $e;
                    }
                    Notification::make()->title('Assigned')->success()->send();
                    $this->redirect(BookingSupportRequestResource::getUrl('view', ['record' => $record->getKey()]));
                });
        }

        if ($record->status === BookingSupportRequest::STATUS_OPEN && $record->assigned_to_user_id !== null) {
            $reassignOptions = collect($assignableHandlers)->except($record->assigned_to_user_id)->toArray();
            $actions[] = Action::make('reassign')
                ->label('Reassign')
                ->visible(fn (): bool => $this->getRecord()->status === BookingSupportRequest::STATUS_OPEN && $this->getRecord()->assigned_to_user_id !== null)
                ->form([
                    Forms\Components\Hidden::make('expected_version')->default((int) $record->version),
                    Select::make('assigned_to_user_id')
                        ->label('Assignee')
                        ->options($reassignOptions)
                        ->required(),
                ])
                ->action(function (Action $action, array $data) use ($service, $record) {
                    $handler = BookingSupportRequestResource::authorizeHandler();
                    try {
                        $service->reassign($handler, (int) $record->getKey(), (int) $data['assigned_to_user_id'], (int) ($data['expected_version'] ?? 0));
                    } catch (HttpException $e) {
                        if ($e->getStatusCode() === 409) {
                            Notification::make()->title('Conflict')->body($e->getMessage())->danger()->send();
                            $action->halt();

                            return;
                        }
                        throw $e;
                    } catch (ValidationException $e) {
                        throw $e;
                    }
                    Notification::make()->title('Reassigned')->success()->send();
                    $this->redirect(BookingSupportRequestResource::getUrl('view', ['record' => $record->getKey()]));
                });
        }

        if ($record->status === BookingSupportRequest::STATUS_OPEN) {
            $actions[] = Action::make('resolve')
                ->label('Resolve')
                ->visible(fn (): bool => $this->getRecord()->status === BookingSupportRequest::STATUS_OPEN)
                ->form([
                    Forms\Components\Hidden::make('expected_version')->default((int) $record->version),
                    Textarea::make('resolution_body')->required()->maxLength(2000),
                ])
                ->action(function (Action $action, array $data) use ($service, $record) {
                    $handler = BookingSupportRequestResource::authorizeHandler();
                    try {
                        $service->resolve($handler, (int) $record->getKey(), (string) $data['resolution_body'], (int) ($data['expected_version'] ?? 0));
                    } catch (HttpException $e) {
                        if ($e->getStatusCode() === 409) {
                            Notification::make()->title('Conflict')->body($e->getMessage())->danger()->send();
                            $action->halt();

                            return;
                        }
                        throw $e;
                    } catch (ValidationException $e) {
                        throw $e;
                    }
                    Notification::make()->title('Resolved')->success()->send();
                    $this->redirect(BookingSupportRequestResource::getUrl('view', ['record' => $record->getKey()]));
                });
        }

        return $actions;
    }
}
