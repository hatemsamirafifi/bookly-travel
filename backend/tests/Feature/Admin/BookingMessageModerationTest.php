<?php

namespace Tests\Feature\Admin;

use App\Domains\Admin\Models\AdminRole;
use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingConversation;
use App\Domains\Booking\Models\BookingMessageReport;
use App\Filament\Resources\AdminRoleResource\Pages\CreateAdminRole;
use App\Filament\Resources\AdminRoleResource\Pages\EditAdminRole;
use App\Filament\Resources\BookingMessageReportResource;
use App\Filament\Resources\BookingMessageReportResource\Pages\ViewBookingMessageReport;
use App\Filament\Resources\GovernanceAuditResource\Pages\ListGovernanceAudits;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class BookingMessageModerationTest extends TestCase
{
    // The report page requires a committed audit on a real connection.
    use DatabaseTruncation;

    // PostgreSQL also truncates dependent fixture tables through their foreign keys.
    protected array $tablesToTruncate = ['admin_roles', 'categories', 'governance_audit_logs', 'users'];

    private const REPORTED_BODY = '<strong>Private booking message</strong>';

    private const OTHER_BODY = 'Unreported message from the same conversation';

    protected function setUp(): void
    {
        parent::setUp();

        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
    }

    public function test_only_active_admins_with_the_report_grant_can_open_the_report_routes(): void
    {
        $report = $this->createReport();
        $index = BookingMessageReportResource::getUrl();
        $detail = BookingMessageReportResource::getUrl('view', ['record' => $report]);

        $this->get($detail)->assertRedirect(route('filament.admin.auth.login'));

        $adminWithoutGrant = User::factory()->admin()->create(['status' => 'active']);
        $adminWithoutGrant->adminPermission()->create(['flags' => ['manage_bookings' => true]]);
        $this->actingAs($adminWithoutGrant)->get($index)->assertForbidden();
        $this->get($detail)->assertForbidden();

        $reviewer = $this->createReviewer();
        $reviewer->forceFill(['status' => 'suspended'])->save();
        $this->actingAs($reviewer)->get($detail)->assertForbidden();

        $this->assertDatabaseMissing('governance_audit_logs', [
            'action' => 'booking_message_report.view',
            'target_id' => $report->id,
        ]);
    }

    public function test_metadata_list_withholds_text_and_review_audits_only_the_exact_reported_message(): void
    {
        $report = $this->createReport();
        $reviewer = $this->createReviewer();

        $list = $this->actingAs($reviewer)->get(BookingMessageReportResource::getUrl())
            ->assertOk()
            ->assertSee('fraud')
            ->assertDontSee(self::REPORTED_BODY)
            ->assertDontSee(self::OTHER_BODY);

        $this->assertTrue($list->headers->hasCacheControlDirective('no-store'));
        $this->assertDatabaseMissing('governance_audit_logs', [
            'action' => 'booking_message_report.view',
            'target_id' => $report->id,
        ]);

        $detail = $this->get(BookingMessageReportResource::getUrl('view', ['record' => $report]))
            ->assertOk()
            ->assertSee(self::REPORTED_BODY)
            ->assertDontSee(self::REPORTED_BODY, escape: false)
            ->assertDontSee(self::OTHER_BODY);

        $this->assertTrue($detail->headers->hasCacheControlDirective('private'));
        $this->assertTrue($detail->headers->hasCacheControlDirective('no-store'));
        $audit = GovernanceAuditLog::query()
            ->where('action', 'booking_message_report.view')
            ->where('target_type', 'booking_message_report')
            ->where('target_id', $report->id)
            ->sole();

        $this->assertSame($reviewer->id, $audit->actor_id);
        $this->assertSame('booking_message_moderation', $audit->metadata['purpose']);
        $this->assertNull($audit->before_state);
        $this->assertNull($audit->after_state);
        $this->assertStringNotContainsString(self::REPORTED_BODY, $audit->toJson());
    }

    public function test_reported_text_is_withheld_if_the_access_audit_cannot_persist(): void
    {
        $report = $this->createReport();
        GovernanceAuditLog::creating(fn (GovernanceAuditLog $log): bool => $log->action !== 'booking_message_report.view');

        $this->actingAs($this->createReviewer())
            ->get(BookingMessageReportResource::getUrl('view', ['record' => $report]))
            ->assertStatus(503)
            ->assertDontSee(self::REPORTED_BODY);
    }

    public function test_reported_text_is_withheld_inside_an_uncommitted_transaction(): void
    {
        $report = $this->createReport();
        $this->actingAs($this->createReviewer());

        DB::transaction(function () use ($report): void {
            $this->get(BookingMessageReportResource::getUrl('view', ['record' => $report]))
                ->assertStatus(503)
                ->assertDontSee(self::REPORTED_BODY);
        });

        $this->assertDatabaseMissing('governance_audit_logs', [
            'action' => 'booking_message_report.view',
            'target_id' => $report->id,
        ]);
    }

    public function test_resolution_records_the_controlled_outcome_and_its_audit(): void
    {
        $report = $this->createReport();
        $reviewer = $this->createReviewer();
        $this->actingAs($reviewer);

        Livewire::test(ViewBookingMessageReport::class, ['record' => $report->getKey()])
            ->callAction('resolve', data: ['resolution' => 'upheld'])
            ->assertHasNoActionErrors()
            ->assertRedirect(BookingMessageReportResource::getUrl());

        $this->assertDatabaseHas('booking_message_reports', [
            'id' => $report->id,
            'status' => 'resolved',
            'resolution' => 'upheld',
            'reviewed_by' => $reviewer->id,
        ]);
        $this->assertNotNull($report->fresh()->reviewed_at);
        $this->assertSame(self::REPORTED_BODY, $report->message()->firstOrFail()->body);
        $audit = GovernanceAuditLog::query()
            ->where('action', 'booking_message_report.resolve')
            ->where('target_id', $report->id)
            ->sole();

        $this->assertSame('upheld', $audit->metadata['resolution']);
        $this->assertSame(['status' => 'open'], $audit->before_state);
        $this->assertSame(['status' => 'resolved'], $audit->after_state);
    }

    public function test_resolution_rolls_back_if_its_audit_cannot_persist(): void
    {
        $report = $this->createReport();
        $this->actingAs($this->createReviewer());
        GovernanceAuditLog::creating(fn (GovernanceAuditLog $log): bool => $log->action !== 'booking_message_report.resolve');

        Livewire::test(ViewBookingMessageReport::class, ['record' => $report->getKey()])
            ->mountAction('resolve')
            ->setActionData(['resolution' => 'dismissed'])
            ->call('callMountedAction')
            ->assertStatus(503);

        $this->assertDatabaseHas('booking_message_reports', ['id' => $report->id, 'status' => 'open', 'resolution' => null]);
        $this->assertDatabaseMissing('governance_audit_logs', ['target_id' => $report->id, 'action' => 'booking_message_report.resolve']);
    }

    public function test_revoking_the_report_grant_blocks_an_already_open_resolution_action(): void
    {
        $report = $this->createReport();
        $reviewer = $this->createReviewer();
        $this->actingAs($reviewer);
        $component = Livewire::test(ViewBookingMessageReport::class, ['record' => $report->getKey()])
            ->mountAction('resolve')
            ->assertDontSee(self::REPORTED_BODY)
            ->setActionData(['resolution' => 'upheld']);

        $reviewer->adminPermission()->delete();

        $component->call('callMountedAction')->assertForbidden();
        $this->assertDatabaseHas('booking_message_reports', ['id' => $report->id, 'status' => 'open', 'resolution' => null]);
    }

    public function test_role_management_cannot_add_a_report_grant_the_actor_does_not_hold(): void
    {
        $role = AdminRole::create([
            'name' => 'Booking operations',
            'slug' => 'booking-operations',
            'permissions' => ['manage_bookings' => true],
        ]);
        $manager = User::factory()->admin()->create(['status' => 'active']);
        $manager->adminRoles()->attach($role);
        $manager->adminPermission()->create(['flags' => ['manage_roles' => true]]);
        $this->actingAs($manager);

        Livewire::test(CreateAdminRole::class)
            ->fillForm([
                'name' => 'Report review',
                'slug' => 'report-review',
                'permissions' => [AdminAuthorizationService::REVIEW_BOOKING_MESSAGE_REPORTS],
            ])
            ->call('create')
            ->assertForbidden();

        Livewire::test(EditAdminRole::class, ['record' => $role->getKey()])
            ->fillForm(['permissions' => ['manage_bookings', AdminAuthorizationService::REVIEW_BOOKING_MESSAGE_REPORTS]])
            ->call('save')
            ->assertForbidden();

        Livewire::test(EditAdminRole::class, ['record' => $role->getKey()])
            ->fillForm(['slug' => 'super_admin'])
            ->call('save')
            ->assertForbidden();

        Livewire::test(EditAdminRole::class, ['record' => $role->getKey()])
            ->fillForm(['name' => 'Updated operations role'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseMissing('admin_roles', ['slug' => 'report-review']);
        $this->assertSame('booking-operations', $role->fresh()->slug);
        $this->assertSame('Updated operations role', $role->fresh()->name);
        $this->assertFalse($role->fresh()->grants(AdminAuthorizationService::REVIEW_BOOKING_MESSAGE_REPORTS));
    }

    public function test_an_authorized_role_manager_can_delegate_the_report_grant(): void
    {
        $manager = User::factory()->admin()->create(['status' => 'active']);
        $manager->adminPermission()->create(['flags' => [
            'manage_roles' => true,
            AdminAuthorizationService::REVIEW_BOOKING_MESSAGE_REPORTS => true,
        ]]);
        $this->actingAs($manager);

        Livewire::test(CreateAdminRole::class)
            ->fillForm([
                'name' => 'Report review',
                'slug' => 'report-review',
                'permissions' => [AdminAuthorizationService::REVIEW_BOOKING_MESSAGE_REPORTS],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $delegate = User::factory()->admin()->create(['status' => 'active']);
        $delegate->adminRoles()->attach(AdminRole::query()->where('slug', 'report-review')->sole());
        $this->actingAs($delegate)->get(BookingMessageReportResource::getUrl())->assertOk();
    }

    public function test_governance_audit_shows_participant_types_only_for_filed_message_reports(): void
    {
        $auditor = User::factory()->admin()->create(['status' => 'active']);
        $auditor->adminPermission()->create(['flags' => ['view_audit_log' => true]]);
        $traveler = User::factory()->traveler()->create();
        $filed = GovernanceAuditLog::create([
            'actor_type' => 'admin',
            'actor_id' => $traveler->id,
            'action' => 'booking_message_report.create',
            'target_type' => 'booking_message_report',
            'metadata' => ['actor_kind' => 'traveler'],
        ]);
        $resolved = GovernanceAuditLog::create([
            'actor_type' => 'admin',
            'actor_id' => $auditor->id,
            'action' => 'booking_message_report.resolve',
            'target_type' => 'booking_message_report',
            'metadata' => ['actor_kind' => 'traveler'],
        ]);
        $this->actingAs($auditor);

        Livewire::test(ListGovernanceAudits::class)
            ->filterTable('actor_type', 'traveler')
            ->assertCanSeeTableRecords([$filed])
            ->assertCanNotSeeTableRecords([$resolved])
            ->assertSeeText('traveler')
            ->filterTable('actor_type', 'admin')
            ->assertCanSeeTableRecords([$resolved])
            ->assertCanNotSeeTableRecords([$filed])
            ->assertSeeText('admin');

        $this->assertTrue($filed->actor->is($traveler));
    }

    private function createReviewer(): User
    {
        $reviewer = User::factory()->admin()->create(['status' => 'active']);
        $reviewer->adminPermission()->create(['flags' => [AdminAuthorizationService::REVIEW_BOOKING_MESSAGE_REPORTS => true]]);

        return $reviewer;
    }

    private function createReport(): BookingMessageReport
    {
        $traveler = User::factory()->traveler()->create();
        $tour = makeSearchableTour();
        $booking = Booking::create([
            'reference' => Booking::generateReference(),
            'traveler_id' => $traveler->id,
            'tour_id' => $tour->id,
            'tour_date' => now()->addDay(),
            'participant_count' => 1,
            'price_per_person' => 5000,
            'total_price' => 5000,
            'currency' => 'EUR',
            'status' => Booking::STATUS_CONFIRMED,
        ]);
        $conversation = BookingConversation::create([
            'booking_id' => $booking->id,
            'traveler_user_id' => $traveler->id,
            'supplier_user_id' => $tour->partner->user_id,
        ]);

        $reported = $conversation->messages()->create([
            'sender_type' => 'supplier',
            'sender_user_id' => $conversation->supplier_user_id,
            'client_request_id' => Str::uuid()->toString(),
            'body' => self::REPORTED_BODY,
        ]);
        $conversation->messages()->create([
            'sender_type' => 'supplier',
            'sender_user_id' => $conversation->supplier_user_id,
            'client_request_id' => Str::uuid()->toString(),
            'body' => self::OTHER_BODY,
        ]);

        return BookingMessageReport::create([
            'message_id' => $reported->id,
            'reporter_type' => 'traveler',
            'reporter_user_id' => $traveler->id,
            'reason' => 'fraud',
        ]);
    }
}
