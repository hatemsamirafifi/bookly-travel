<?php

namespace App\Domains\Partner\Support;

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Partner\Models\PartnerMemberInvitation;
use App\Domains\Partner\Models\PartnerMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Fail-closed governance audit writer for partner team mutations (Spec 031).
 *
 * Every write validates the action catalog and morph alias lengths, redacts
 * sensitive keys recursively, and vetoes the surrounding transaction when the
 * append-only audit row cannot be persisted.
 */
final class PartnerTeamAuditWriter
{
    /** @var list<string> */
    public const FORBIDDEN_KEYS = [
        'token',
        'plain_text_token',
        'plaintext_token',
        'accept_url',
        'token_hash',
        'password',
        'password_hash',
        'suspend_reason',
        'email',
        'user_email',
        'secret',
        'authorization',
        'cookie',
    ];

    public function __construct(private readonly GovernanceAuditService $audit) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>  $metadata
     */
    public function recordForActor(
        User $actor,
        string $action,
        PartnerMembership|PartnerMemberInvitation $target,
        ?array $before = null,
        ?array $after = null,
        array $metadata = [],
    ): GovernanceAuditLog {
        $this->assertValidAction($action);
        $this->assertActorTypeLength($actor);
        $this->assertTargetTypeLength($target);

        $entry = $this->audit->log(
            $actor,
            $action,
            $target,
            before: $this->sanitizePayload($before),
            after: $this->sanitizePayload($after),
            metadata: $this->sanitizePayload($metadata) ?? [],
        );

        return $this->assertPersisted($entry);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>  $metadata
     */
    public function recordForSystem(
        string $action,
        PartnerMembership|PartnerMemberInvitation $target,
        ?array $before = null,
        ?array $after = null,
        array $metadata = [],
    ): GovernanceAuditLog {
        $this->assertValidAction($action);
        $this->assertTargetTypeLength($target);

        $entry = $this->audit->logSystem(
            $action,
            $target,
            before: $this->sanitizePayload($before),
            after: $this->sanitizePayload($after),
            metadata: $this->sanitizePayload($metadata) ?? [],
        );

        return $this->assertPersisted($entry);
    }

    /**
     * Execute a mutation and its audit append atomically. Any audit failure
     * vetoes the mutation with HTTP 503 and rolls the transaction back.
     *
     * @param  callable(): mixed  $mutation
     * @param  callable(mixed): mixed  $auditCallback
     */
    public function withAuditedMutation(callable $mutation, callable $auditCallback): mixed
    {
        return DB::transaction(function () use ($mutation, $auditCallback): mixed {
            $result = $mutation();

            try {
                $entry = $auditCallback($result);
            } catch (ServiceUnavailableHttpException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw new ServiceUnavailableHttpException(
                    null,
                    'The team governance audit entry could not be recorded.',
                    $e,
                );
            }

            if (! $entry instanceof GovernanceAuditLog || ! $entry->exists) {
                throw new ServiceUnavailableHttpException(
                    null,
                    'The team governance audit entry could not be recorded.',
                );
            }

            return $result;
        });
    }

    /**
     * Recursively strip every forbidden key from an audit payload.
     *
     * @param  array<array-key, mixed>|null  $payload
     * @return array<array-key, mixed>|null
     */
    public function sanitizePayload(?array $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        $clean = [];
        foreach ($payload as $key => $value) {
            if (in_array(strtolower((string) $key), self::FORBIDDEN_KEYS, true)) {
                continue;
            }

            $clean[$key] = is_array($value)
                ? $this->sanitizePayload($value)
                : $value;
        }

        return $clean;
    }

    /**
     * @return array{role: string, status: string}
     */
    public function membershipSnapshot(PartnerMembership $membership): array
    {
        return [
            'role' => $membership->role,
            'status' => $membership->status,
        ];
    }

    /**
     * @return array{status: string, proposed_role: string, resend_count: int}
     */
    public function invitationSnapshot(PartnerMemberInvitation $invitation): array
    {
        return [
            'status' => $invitation->status,
            'proposed_role' => $invitation->proposed_role,
            'resend_count' => (int) $invitation->resend_count,
        ];
    }

    private function assertValidAction(string $action): void
    {
        if (! PartnerTeamAuditActions::isValid($action)) {
            throw new InvalidArgumentException("Unknown or overlong partner team audit action [{$action}].");
        }
    }

    private function assertActorTypeLength(User $actor): void
    {
        if (strlen($actor->getMorphClass()) > PartnerTeamAuditActions::MAX_ACTOR_TYPE_LENGTH) {
            throw new InvalidArgumentException('Partner team audit actor_type exceeds the maximum length.');
        }
    }

    private function assertTargetTypeLength(PartnerMembership|PartnerMemberInvitation $target): void
    {
        if (strlen($target->getMorphClass()) > PartnerTeamAuditActions::MAX_TARGET_TYPE_LENGTH) {
            throw new InvalidArgumentException('Partner team audit target_type exceeds the maximum length.');
        }
    }

    private function assertPersisted(GovernanceAuditLog $entry): GovernanceAuditLog
    {
        if (! $entry->exists) {
            throw new ServiceUnavailableHttpException(
                null,
                'The team governance audit entry could not be recorded.',
            );
        }

        return $entry;
    }
}
