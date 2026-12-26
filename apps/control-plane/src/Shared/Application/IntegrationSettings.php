<?php

declare(strict_types=1);

namespace ControlPlane\Shared\Application;

use ControlPlane\Billing\Authorization\FinancialOperator;
use ControlPlane\Identity\Application\AuthSecurityService;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Privacy\ControlPrivacyOperator;
use ControlPlane\Shared\Domain\IdentifierPolicy;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class IntegrationSettings
{
    public function __construct(
        private Connection $db,
        private AuthSecurityService $auth,
        private ControlPrivacyOperator $privacy,
    ) {
    }

    public function authorize(ControlUserPrincipal $actor, string $area, bool $lock = false): void
    {
        $permitted = match ($area) {
            'payment' => FinancialOperator::isAuthorized($this->db, $actor->id(), $lock),
            'analytics' => $this->privacy->isAuthorized($actor->id(), $lock),
            default => false,
        };
        if (!$permitted) {
            throw new AccessDeniedException();
        }
        $this->auth->requireSensitiveMfa($actor);
        $sql = "SELECT 1 FROM commercial.control_sessions WHERE id = ? AND control_user_id = ?
            AND revoked_at IS NULL AND expires_at > clock_timestamp() AND access_expires_at > clock_timestamp()
            AND primary_authenticated_at = ?::timestamptz AND mfa_authenticated_at = ?::timestamptz";
        $session = $this->db->fetchOne($sql . ($lock ? ' FOR SHARE' : ''), [
            $actor->sessionId(), $actor->id(), $actor->primaryAuthenticatedAt()?->format('Y-m-d H:i:s.uP'),
            $actor->mfaAuthenticatedAt()?->format('Y-m-d H:i:s.uP'),
        ]);
        if ($session === false) {
            throw new AccessDeniedException();
        }
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(): string $apply Returns the affected record identifier.
     */
    public function update(
        ControlUserPrincipal $actor,
        string $area,
        string $provider,
        string $key,
        #[\SensitiveParameter] array $input,
        string $correlation,
        callable $apply,
    ): void {
        $key = IdentifierPolicy::opaqueKey($key);
        $scope = 'integration.' . $area . '.' . IdentifierPolicy::machineCode($provider, 24) . '.' . $actor->id();
        $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
        $this->db->transactional(function (Connection $db) use ($actor, $area, $provider, $key, $scope, $hash, $correlation, $apply): void {
            $this->authorize($actor, $area, true);
            $db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['integration.' . $area . '.' . $provider]);
            $record = $db->fetchAssociative("SELECT encode(request_sha256, 'hex') AS fingerprint, status FROM commercial.idempotency_keys WHERE scope = ? AND idempotency_key = ?", [$scope, $key]);
            if ($record !== false) {
                if ($record['status'] !== 'completed' || !hash_equals($record['fingerprint'], $hash)) {
                    throw new \DomainException('The operation key was already used.');
                }
                return;
            }
            $id = $apply();
            $this->authorize($actor, $area, true);
            $db->executeStatement("INSERT INTO commercial.idempotency_keys (scope, idempotency_key, request_sha256, status, result_reference, expires_at) VALUES (?, ?, decode(?, 'hex'), 'completed', ?, now() + interval '24 hours')", [$scope, $key, $hash, $id]);
            $db->executeStatement("INSERT INTO commercial.audit_events (actor_type, actor_id, action, resource_type, resource_id, correlation_id, outcome) VALUES ('control_user', ?, ?, ?, ?, ?, 'success')", [
                $actor->id(), $area . '.settings_updated', $area . '_provider', $id, $correlation,
            ]);
        });
    }
}
