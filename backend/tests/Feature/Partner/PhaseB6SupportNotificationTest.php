<?php

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Booking\Services\BookingSupportNotificationService;
use App\Domains\Booking\Services\BookingSupportRequestService;
use App\Domains\Partner\Models\Notification;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerSettings;
use App\Filament\Resources\BookingSupportRequestResource\Pages\ViewBookingSupportRequest;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

function b6nPartner(?string $userLocale = 'en', ?string $settingsLocale = null): array
{
    $user = User::factory()->partner()->create([
        'status' => 'active',
        'locale' => $userLocale,
    ]);
    $partner = Partner::create([
        'user_id' => $user->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ]);
    if ($settingsLocale !== null) {
        PartnerSettings::create([
            'partner_id' => $partner->id,
            'locale' => $settingsLocale,
        ]);
    }
    $token = $user->createToken('b6n', ['*'])->plainTextToken;

    return [$user, $partner, $token];
}

function b6nHandler(string $name = 'Confidential Handler', ?string $email = null): User
{
    $handler = User::factory()->admin()->create([
        'name' => $name,
        'email' => $email ?? 'secret-handler-' . Str::lower(Str::random(10)) . '@example.test',
        'status' => 'active',
    ]);
    $handler->adminPermission()->create([
        'flags' => [
            AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS => true,
        ],
    ]);

    return $handler->fresh(['adminPermission', 'adminRoles']);
}

function b6nCreateCase(Partner $partner, User $creator, string $requestBody = 'Private supplier request text', ?User $traveler = null): array
{
    $traveler ??= User::factory()->traveler()->create([
        'name' => 'Traveler Secret Name',
        'email' => 'traveler-pii-' . Str::lower(Str::random(10)) . '@example.test',
        'status' => 'active',
    ]);
    $category = Category::firstOrCreate(
        ['slug' => 'b6n-cat'],
        ['name' => 'B6N', 'is_active' => true, 'display_order' => 1]
    );
    $tour = Tour::create([
        'partner_id' => $partner->id,
        'category_id' => $category->id,
        'slug' => 'b6n-tour-' . Str::random(8),
        'location' => 'Rome',
        'duration_minutes' => 60,
        'duration_label' => '1h',
        'group_size_min' => 1,
        'group_size_max' => 5,
        'price_amount' => 7500,
        'status' => 'published',
    ]);
    $booking = Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $traveler->id,
        'tour_id' => $tour->id,
        'accepted_partner_id' => $partner->id,
        'tour_date' => '2026-12-15',
        'participant_count' => 1,
        'price_per_person' => 7500,
        'total_price' => 7500,
        'currency' => 'EUR',
        'status' => Booking::STATUS_CONFIRMED,
        'locale' => 'en',
    ]);
    $case = BookingSupportRequest::create([
        'reference' => BookingSupportRequest::generateReference(),
        'booking_id' => $booking->id,
        'accepted_partner_id' => $partner->id,
        'created_by_user_id' => $creator->id,
        'category' => BookingSupportRequest::CATEGORY_PAYMENT_OR_REFUND,
        'status' => BookingSupportRequest::STATUS_OPEN,
        'request_body' => $requestBody,
        'version' => 1,
        'idempotency_key' => 'b6n-' . Str::random(12),
        'payload_fingerprint' => hash('sha256', $requestBody . $booking->id),
    ]);

    return [$booking, $case, $traveler];
}

it('emits exactly one in-app notification on resolve via service and Filament, visible only to the accepted supplier', function (): void {
    [$ownerA, $partnerA, $tokenA] = b6nPartner('en', 'en');
    [, , $tokenB] = b6nPartner('en', 'en');
    $handler = b6nHandler('Admin Handler One', 'handler1@example.test');
    $handler2 = b6nHandler('Admin Handler Two', 'handler2@example.test');
    $service = app(BookingSupportRequestService::class);

    [$booking1, $case1] = b6nCreateCase($partnerA, $ownerA, 'CONFIDENTIAL_REQ_1');
    [$booking2, $case2] = b6nCreateCase($partnerA, $ownerA, 'CONFIDENTIAL_REQ_2');

    // Fake mail and queue after fixture creation so Tour Scout observer jobs do not pollute assertions.
    Mail::fake();
    Queue::fake();

    // Assign and reassign emit ZERO notifications.
    $service->assign($handler, (int) $case1->id, (int) $handler->id, 1);
    $service->reassign($handler, (int) $case1->id, (int) $handler2->id, 2);
    expect(Notification::query()->count())->toBe(0);

    // Resolve via service emits exactly ONE notification.
    $service->resolve($handler2, (int) $case1->id, 'CONFIDENTIAL_RES_1', 3);

    $notifications = Notification::query()
        ->where('partner_id', $partnerA->id)
        ->where('type', BookingSupportNotificationService::TYPE_RESOLVED)
        ->get();
    expect($notifications)->toHaveCount(1);

    $notif = $notifications->first();
    expect($notif->title)->toBe('Support request resolved');
    expect($notif->body)->toContain($case1->reference)->toContain($booking1->reference);
    expect($notif->data)->toEqual([
        'case_reference' => $case1->reference,
        'booking_reference' => $booking1->reference,
        'category' => BookingSupportRequest::CATEGORY_PAYMENT_OR_REFUND,
        'locale' => 'en',
        'action_url' => "/en/partner/bookings/{$booking1->reference}?support_request={$case1->reference}",
    ]);

    // Zero external email, queue jobs, or booking notification intents.
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
    expect(BookingNotificationIntent::query()->count())->toBe(0);

    // Readable via Partner Notifications API by accepted supplier, concealed from foreign partner.
    app('auth')->forgetGuards();
    $listA = $this->flushHeaders()->getJson('/api/partner/notifications', ['Authorization' => 'Bearer ' . $tokenA])->assertOk();
    expect($listA->json('data'))->toHaveCount(1);
    expect($listA->json('data.0.type'))->toBe(BookingSupportNotificationService::TYPE_RESOLVED);
    expect($listA->json('data.0.data.case_reference'))->toBe($case1->reference);

    app('auth')->forgetGuards();
    $listB = $this->flushHeaders()->getJson('/api/partner/notifications', ['Authorization' => 'Bearer ' . $tokenB])->assertOk();
    expect($listB->json('data'))->toHaveCount(0);

    // Resolve via Filament Livewire action emits exactly ONE notification as well.
    auth()->shouldUse('web');
    Livewire::actingAs($handler, 'web')
        ->test(ViewBookingSupportRequest::class, ['record' => $case2->getKey()])
        ->callAction('resolve', [
            'expected_version' => 1,
            'resolution_body' => 'CONFIDENTIAL_RES_2',
        ]);

    expect(Notification::query()->where('partner_id', $partnerA->id)->count())->toBe(2);
    expect(
        Notification::query()
            ->where('partner_id', $partnerA->id)
            ->whereRaw("data->>'case_reference' = ?", [$case2->reference])
            ->count()
    )->toBe(1);
    expect($booking2->fresh()->status)->toBe(Booking::STATUS_CONFIRMED);
});

it('localizes notifications in EN, ES, and IT with deterministic fallback precedence and BCP-47 normalization', function (): void {
    $handler = b6nHandler();
    $service = app(BookingSupportRequestService::class);
    $notifier = app(BookingSupportNotificationService::class);

    // 1. partner_settings.locale takes priority over owner user.locale.
    [$ownerEs, $partnerEs] = b6nPartner('it', 'es');
    [$bookingEs, $caseEs] = b6nCreateCase($partnerEs, $ownerEs);
    $service->resolve($handler, (int) $caseEs->id, 'Resolved ES', 1);
    $nEs = Notification::query()->whereRaw("data->>'case_reference' = ?", [$caseEs->reference])->sole();
    expect($nEs->data['locale'])->toBe('es');
    expect($nEs->title)->toBe('Solicitud de soporte resuelta');
    expect($nEs->body)->toContain($caseEs->reference)->toContain($bookingEs->reference);
    expect($nEs->data['action_url'])->toBe("/es/partner/bookings/{$bookingEs->reference}?support_request={$caseEs->reference}");

    // 2. When partner_settings is missing, owner user.locale applies.
    [$ownerIt, $partnerIt] = b6nPartner('it', null);
    [$bookingIt, $caseIt] = b6nCreateCase($partnerIt, $ownerIt);
    $service->resolve($handler, (int) $caseIt->id, 'Resolved IT', 1);
    $nIt = Notification::query()->whereRaw("data->>'case_reference' = ?", [$caseIt->reference])->sole();
    expect($nIt->data['locale'])->toBe('it');
    expect($nIt->title)->toBe('Richiesta di supporto risolta');
    expect($nIt->body)->toContain($caseIt->reference)->toContain($bookingIt->reference);
    expect($nIt->data['action_url'])->toBe("/it/partner/bookings/{$bookingIt->reference}?support_request={$caseIt->reference}");

    // 3. When settings and owner locales are blank/unsupported, creator.locale applies.
    [$ownerFallback, $partnerFallback] = b6nPartner('en', null);
    $ownerFallback->setAttribute('locale', 'fr');
    $creatorEs = User::factory()->partner()->create(['status' => 'active', 'locale' => 'es']);
    [, $caseCreator] = b6nCreateCase($partnerFallback, $creatorEs);
    $caseCreator->setRelation('acceptedSupplier', $partnerFallback->setRelation('user', $ownerFallback)->setRelation('settings', null));
    $caseCreator->setRelation('creator', $creatorEs);
    expect($notifier->resolveLocale($caseCreator))->toBe('es');

    // 4. BCP-47 / underscore / blank / unsupported normalization verified directly on resolveLocale()
    // (PostgreSQL CHECK constrains persisted users.locale and partner_settings.locale to 2-char codes).
    $inMemoryCase = clone $caseEs;
    $inMemoryCase->loadMissing(['acceptedSupplier.settings', 'acceptedSupplier.user', 'creator']);
    $inMemoryCase->acceptedSupplier->settings->setAttribute('locale', 'es-ES');
    expect($notifier->resolveLocale($inMemoryCase))->toBe('es');
    $inMemoryCase->acceptedSupplier->settings->setAttribute('locale', 'it_IT');
    expect($notifier->resolveLocale($inMemoryCase))->toBe('it');
    $inMemoryCase->acceptedSupplier->settings->setAttribute('locale', 'EN-US');
    expect($notifier->resolveLocale($inMemoryCase))->toBe('en');
    $inMemoryCase->acceptedSupplier->settings->setAttribute('locale', '  ');
    $inMemoryCase->acceptedSupplier->user->setAttribute('locale', 'ja');
    $inMemoryCase->creator->setAttribute('locale', 'fr-FR');
    expect($notifier->resolveLocale($inMemoryCase))->toBe('en');

    // 5. Persisted EN default fallback.
    [$ownerEn, $partnerEn] = b6nPartner('en', null);
    [, $caseEn] = b6nCreateCase($partnerEn, $ownerEn);
    $service->resolve($handler, (int) $caseEn->id, 'Resolved EN', 1);
    $nEn = Notification::query()->whereRaw("data->>'case_reference' = ?", [$caseEn->reference])->sole();
    expect($nEn->data['locale'])->toBe('en');
    expect($nEn->title)->toBe('Support request resolved');
});

it('prevents leakage of request text, resolution text, admin PII, and traveler PII in notifications and audit logs', function (): void {
    [$owner, $partner] = b6nPartner('en', 'en');
    $handler = b6nHandler('Secret Handler Name', 'secret.admin.internal@example.test');
    [$booking, $case, $traveler] = b6nCreateCase($partner, $owner, 'PRIVATE_REQUEST_PAN_4242');

    app(BookingSupportRequestService::class)->resolve(
        $handler,
        (int) $case->id,
        'INTERNAL_RESOLUTION_NOTE_XYZ987',
        1,
    );

    $notification = Notification::query()->whereRaw("data->>'case_reference' = ?", [$case->reference])->sole();
    $audit = GovernanceAuditLog::query()->where('target_type', 'booking_support_request')->where('target_id', $case->id)->sole();

    $notifJson = json_encode($notification->toArray(), JSON_THROW_ON_ERROR);
    $auditJson = json_encode($audit->toArray(), JSON_THROW_ON_ERROR);

    foreach ([
        'PRIVATE_REQUEST_PAN_4242',
        'INTERNAL_RESOLUTION_NOTE_XYZ987',
        'Secret Handler Name',
        'secret.admin.internal@example.test',
        'Traveler Secret Name',
        $traveler->email,
    ] as $forbidden) {
        expect($notifJson)->not->toContain($forbidden);
        expect($auditJson)->not->toContain($forbidden);
    }

    expect($notification->body)->toContain($case->reference)->toContain($booking->reference);
});

it('deduplicates repeated resolve calls and direct notifyResolved invocations', function (): void {
    [$owner, $partner] = b6nPartner('en', 'en');
    $handler = b6nHandler();
    [, $case] = b6nCreateCase($partner, $owner);
    $service = app(BookingSupportRequestService::class);
    $notifier = app(BookingSupportNotificationService::class);

    $resolved = $service->resolve($handler, (int) $case->id, 'Done once', 1);

    // Repeated resolve rejected with 409 and keeps count strictly 1.
    try {
        $service->resolve($handler, (int) $case->id, 'Done twice', 1);
        $this->fail('Expected 409 on repeated resolve with stale version.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }

    try {
        $service->resolve($handler, (int) $case->id, 'Done again', (int) $resolved->version);
        $this->fail('Expected 409 on repeated resolve of already-resolved case.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }

    // Direct repeated notifyResolved returns the exact same row ID.
    $first = Notification::query()->whereRaw("data->>'case_reference' = ?", [$case->reference])->sole();
    $second = $notifier->notifyResolved($resolved);
    expect($second->id)->toBe($first->id);
    expect(Notification::query()->whereRaw("data->>'case_reference' = ?", [$case->reference])->count())->toBe(1);

    // Unresolved case passed directly to notifyResolved fails closed.
    [, $openCase] = b6nCreateCase($partner, $owner);
    expect(fn () => $notifier->notifyResolved($openCase))->toThrow(InvalidArgumentException::class);
});

it('rolls back resolution and audit atomically when notification creation fails or throws, and vice versa', function (): void {
    [$owner, $partner] = b6nPartner('en', 'en');
    $handler = b6nHandler();
    [, $case] = b6nCreateCase($partner, $owner);
    $service = app(BookingSupportRequestService::class);

    // 1. Notification::creating returns false -> rolls back case and audit log.
    Notification::creating(static fn (): bool => false);
    try {
        $service->resolve($handler, (int) $case->id, 'Must roll back', 1);
        $this->fail('Expected RuntimeException when notification creation returns false.');
    } catch (RuntimeException) {
        // expected
    } finally {
        Notification::flushEventListeners();
    }

    $case->refresh();
    expect($case->status)->toBe(BookingSupportRequest::STATUS_OPEN);
    expect((int) $case->version)->toBe(1);
    expect($case->resolution_body)->toBeNull();
    expect($case->resolved_at)->toBeNull();
    expect($case->resolved_by_user_id)->toBeNull();
    expect(Notification::query()->whereRaw("data->>'case_reference' = ?", [$case->reference])->count())->toBe(0);
    expect(GovernanceAuditLog::query()->where('target_type', 'booking_support_request')->where('target_id', $case->id)->count())->toBe(0);

    // 2. Notification::creating throws -> rolls back case and audit log.
    Notification::creating(static function (): void {
        throw new RuntimeException('Simulated notification store outage.');
    });
    try {
        $service->resolve($handler, (int) $case->id, 'Must roll back on throw', 1);
        $this->fail('Expected RuntimeException when notification creation throws.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('Simulated notification store outage.');
    } finally {
        Notification::flushEventListeners();
    }

    $case->refresh();
    expect($case->status)->toBe(BookingSupportRequest::STATUS_OPEN);
    expect((int) $case->version)->toBe(1);
    expect(GovernanceAuditLog::query()->where('target_type', 'booking_support_request')->where('target_id', $case->id)->count())->toBe(0);
    expect(Notification::query()->whereRaw("data->>'case_reference' = ?", [$case->reference])->count())->toBe(0);

    // 3. GovernanceAuditLog::creating returns false -> rolls back case and creates 0 notifications.
    GovernanceAuditLog::creating(static fn (GovernanceAuditLog $log): bool => $log->action !== 'booking_support_request.resolve');
    try {
        $service->resolve($handler, (int) $case->id, 'Must roll back on audit veto', 1);
        $this->fail('Expected 503 when audit creation is vetoed.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(503);
    } finally {
        GovernanceAuditLog::flushEventListeners();
    }

    $case->refresh();
    expect($case->status)->toBe(BookingSupportRequest::STATUS_OPEN);
    expect((int) $case->version)->toBe(1);
    expect(Notification::query()->whereRaw("data->>'case_reference' = ?", [$case->reference])->count())->toBe(0);
});

it('registers no automated destructive deletion or redaction schedule for booking support requests', function (): void {
    $events = app(Schedule::class)->events();
    foreach ($events as $event) {
        $summary = strtolower(($event->command ?? '') . ' ' . ($event->description ?? ''));
        expect($summary)->not->toContain('booking_support');
        expect($summary)->not->toContain('support_request');
        expect($summary)->not->toContain('support-request');
        expect($summary)->not->toContain('purge');
        expect($summary)->not->toContain('redact');
    }
});

it('guarantees a single notification and resolve audit under real concurrent PostgreSQL resolve workers', function (): void {
    // Commit fixture rows outside RefreshDatabase's transaction using a separate
    // bootstrap script pattern: spawn two real PHP processes against committed state.
    $cleanupIds = [];

    $dsn = sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        config('database.connections.pgsql.host'),
        config('database.connections.pgsql.port'),
        config('database.connections.pgsql.database'),
    );
    $pdo = new PDO($dsn, (string) config('database.connections.pgsql.username'), (string) config('database.connections.pgsql.password'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    $suffix = Str::lower(Str::random(10));
    $catId = (int) $pdo->query('SELECT id FROM categories LIMIT 1')->fetchColumn();
    if ($catId === 0) {
        $stmt = $pdo->prepare('INSERT INTO categories (name, slug, is_active, display_order, created_at, updated_at) VALUES (?, ?, true, 1, now(), now()) RETURNING id');
        $stmt->execute(['Race Cat', 'race-cat-' . $suffix]);
        $catId = (int) $stmt->fetchColumn();
        $cleanupIds['category'] = $catId;
    }

    $insUser = $pdo->prepare('INSERT INTO users (name, email, password, role, status, locale, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, now(), now()) RETURNING id');
    $insUser->execute(['Race Owner', "race-owner-{$suffix}@example.test", 'x', 'partner', 'active', 'es']);
    $ownerId = (int) $insUser->fetchColumn();

    $insUser->execute(['Race Traveler', "race-trav-{$suffix}@example.test", 'x', 'traveler', 'active', 'en']);
    $travelerId = (int) $insUser->fetchColumn();

    $insUser->execute(['Race Handler', "race-handler-{$suffix}@example.test", 'x', 'admin', 'active', 'en']);
    $handlerId = (int) $insUser->fetchColumn();

    $pdo->prepare('INSERT INTO admin_permissions (user_id, flags, created_at, updated_at) VALUES (?, ?::jsonb, now(), now())')
        ->execute([$handlerId, json_encode([AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS => true], JSON_THROW_ON_ERROR)]);

    $stmt = $pdo->prepare('INSERT INTO partners (user_id, role, onboarding_status, is_active, created_at, updated_at) VALUES (?, ?, ?, true, now(), now()) RETURNING id');
    $stmt->execute([$ownerId, 'partner', 'approved']);
    $partnerId = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("INSERT INTO tours (partner_id, category_id, slug, location, duration_minutes, duration_label, group_size_min, group_size_max, price_amount, status, created_at, updated_at) VALUES (?, ?, ?, 'Rome', 60, '1h', 1, 5, 5000, 'published', now(), now()) RETURNING id");
    $stmt->execute([$partnerId, $catId, 'race-tour-' . $suffix]);
    $tourId = (int) $stmt->fetchColumn();

    $bookingRef = 'BK-' . strtoupper(Str::random(8));
    $stmt = $pdo->prepare("INSERT INTO bookings (reference, traveler_id, tour_id, accepted_partner_id, tour_date, participant_count, price_per_person, total_price, currency, status, locale, idempotency_key, created_at, updated_at) VALUES (?, ?, ?, ?, '2026-12-20', 1, 5000, 5000, 'EUR', 'confirmed', 'en', ?, now(), now()) RETURNING id");
    $stmt->execute([$bookingRef, $travelerId, $tourId, $partnerId, 'race-bk-' . $suffix]);
    $bookingId = (int) $stmt->fetchColumn();

    $caseRef = 'BSR-' . strtoupper(Str::random(10));
    $stmt = $pdo->prepare("INSERT INTO booking_support_requests (reference, booking_id, accepted_partner_id, created_by_user_id, category, status, request_body, version, idempotency_key, payload_fingerprint, created_at, updated_at) VALUES (?, ?, ?, ?, 'payment_or_refund', 'open', 'Race request', 1, ?, ?, now(), now()) RETURNING id");
    $stmt->execute([$caseRef, $bookingId, $partnerId, $ownerId, 'race-idem-' . $suffix, hash('sha256', 'race-' . $suffix)]);
    $caseId = (int) $stmt->fetchColumn();

    $startGate = sys_get_temp_dir() . '/b6n-race-' . $suffix . '.go';
    $workerCode = <<<'PHP'
<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$gate = $argv[1];
$handlerId = (int) $argv[2];
$caseId = (int) $argv[3];

$deadline = microtime(true) + 5.0;
while (! file_exists($gate) && microtime(true) < $deadline) {
    usleep(1000);
}

$handler = App\Models\User::query()->findOrFail($handlerId);
try {
    app(App\Domains\Booking\Services\BookingSupportRequestService::class)->resolve($handler, $caseId, 'Race winner resolution', 1);
    echo "RESOLVED\n";
    exit(0);
} catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
    echo 'HTTP:' . $e->getStatusCode() . "\n";
    exit($e->getStatusCode() === 409 ? 10 : 2);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(3);
}
PHP;
    $workerFile = base_path('bootstrap/cache/b6n-race-worker-' . $suffix . '.php');
    file_put_contents($workerFile, $workerCode);

    try {
        $procs = [];
        $pipesList = [];
        $cmd = [PHP_BINARY, $workerFile, $startGate, (string) $handlerId, (string) $caseId];
        $env = array_merge($_ENV, [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) config('database.connections.pgsql.host'),
            'DB_PORT' => (string) config('database.connections.pgsql.port'),
            'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
            'DB_USERNAME' => (string) config('database.connections.pgsql.username'),
            'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
        ]);
        for ($i = 0; $i < 2; $i++) {
            $pipes = [];
            $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $pipesList[$i] = $pipes;
        }

        usleep(150000);
        file_put_contents($startGate, 'go');

        $outcomes = [];
        for ($i = 0; $i < 2; $i++) {
            $stdout = trim((string) stream_get_contents($pipesList[$i][1]));
            $stderr = trim((string) stream_get_contents($pipesList[$i][2]));
            fclose($pipesList[$i][1]);
            fclose($pipesList[$i][2]);
            $code = proc_close($procs[$i]);
            $outcomes[] = ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
        }

        sort($outcomes);
        $codes = array_column($outcomes, 'code');
        sort($codes);
        expect($codes)->toBe([0, 10]);

        $notifCount = (int) $pdo->query("SELECT count(*) FROM notifications WHERE partner_id = {$partnerId} AND type = 'booking_support_resolved' AND data->>'case_reference' = '{$caseRef}'")->fetchColumn();
        $auditCount = (int) $pdo->query("SELECT count(*) FROM governance_audit_logs WHERE target_type = 'booking_support_request' AND target_id = {$caseId} AND action = 'booking_support_request.resolve'")->fetchColumn();
        $caseRow = $pdo->query("SELECT status, version FROM booking_support_requests WHERE id = {$caseId}")->fetch(PDO::FETCH_ASSOC);

        expect($notifCount)->toBe(1);
        expect($auditCount)->toBe(1);
        expect($caseRow['status'])->toBe('resolved');
        expect((int) $caseRow['version'])->toBe(2);
    } finally {
        @unlink($startGate);
        @unlink($workerFile);
        $pdo->prepare('DELETE FROM notifications WHERE partner_id = ?')->execute([$partnerId]);
        $pdo->prepare("DELETE FROM governance_audit_logs WHERE target_type = 'booking_support_request' AND target_id = ?")->execute([$caseId]);
        $pdo->prepare('DELETE FROM booking_support_requests WHERE id = ?')->execute([$caseId]);
        $pdo->prepare('DELETE FROM bookings WHERE id = ?')->execute([$bookingId]);
        $pdo->prepare('DELETE FROM tours WHERE id = ?')->execute([$tourId]);
        $pdo->prepare('DELETE FROM partners WHERE id = ?')->execute([$partnerId]);
        $pdo->prepare('DELETE FROM admin_permissions WHERE user_id = ?')->execute([$handlerId]);
        $pdo->prepare('DELETE FROM users WHERE id IN (?, ?, ?)')->execute([$ownerId, $travelerId, $handlerId]);
        if (isset($cleanupIds['category'])) {
            $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$cleanupIds['category']]);
        }
    }
});
