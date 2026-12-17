<?php

namespace App\Filament\Resources\BookingMessageReportResource\Pages;

use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Booking\Models\BookingMessageReport;
use App\Filament\Resources\BookingMessageReportResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\DB;
use Throwable;

class ViewBookingMessageReport extends ViewRecord
{
    protected static string $resource = BookingMessageReportResource::class;

    protected static string $view = 'filament.resources.booking-message-reports.view';

    public function boot(): void
    {
        BookingMessageReportResource::authorizeReviewer();
    }

    protected function getViewData(): array
    {
        // Keep reported text out of Livewire update payloads and snapshots.
        if (! request()->isMethod('GET')) {
            return ['message' => null];
        }

        $reviewer = BookingMessageReportResource::authorizeReviewer();
        $report = $this->getRecord();

        // The audit must commit before reading the reported text.
        abort_if(DB::transactionLevel() !== 0, 503, 'Reported message access could not be recorded.');

        try {
            $audit = app(GovernanceAuditService::class)->log(
                $reviewer,
                'booking_message_report.view',
                $report,
                metadata: ['purpose' => 'booking_message_moderation'],
            );
        } catch (Throwable) {
            abort(503, 'Reported message access could not be recorded.');
        }

        abort_unless($audit->exists, 503, 'Reported message access could not be recorded.');

        return ['message' => $report->message()->firstOrFail(['body', 'sender_type', 'created_at'])];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('resolve')
                ->label('Resolve report')
                ->visible(fn (): bool => $this->getRecord()->status === 'open')
                ->form([
                    Select::make('resolution')
                        ->options(['upheld' => 'Upheld', 'dismissed' => 'Dismissed'])
                        ->required()
                        ->in(['upheld', 'dismissed']),
                ])
                ->action(function (Action $action, array $data): void {
                    $reviewer = BookingMessageReportResource::authorizeReviewer();

                    DB::transaction(function () use ($data, $reviewer): void {
                        $report = BookingMessageReport::query()->lockForUpdate()->findOrFail($this->getRecord()->getKey());

                        abort_unless($report->status === 'open', 409, 'This report has already been resolved.');

                        $updated = $report->forceFill([
                            'status' => 'resolved',
                            'reviewed_by' => $reviewer->getKey(),
                            'reviewed_at' => now(),
                            'resolution' => $data['resolution'],
                        ])->save();

                        abort_unless($updated, 503, 'The report resolution could not be recorded.');

                        $audit = app(GovernanceAuditService::class)->log(
                            $reviewer,
                            'booking_message_report.resolve',
                            $report,
                            before: ['status' => 'open'],
                            after: ['status' => 'resolved'],
                            metadata: ['resolution' => $data['resolution']],
                        );

                        abort_unless($audit->exists, 503, 'The report resolution could not be recorded.');
                    });

                    $action->success();
                })
                ->successNotificationTitle('Report resolved')
                ->successRedirectUrl(BookingMessageReportResource::getUrl()),
        ];
    }
}
