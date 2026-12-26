<?php

declare(strict_types=1);

namespace ControlPlane\Shared\Security;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class IntegrationVault
{
    private string $key;

    public function __construct(private Connection $db, #[\SensitiveParameter] string $appSecret)
    {
        if (strlen($appSecret) < 32) {
            throw new \RuntimeException('Integration encryption is not configured.');
        }
        $this->key = hash_hkdf('sha256', $appSecret, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, 'platform/commercial/integration-secrets/v1');
    }

    public function store(string $scope, string $subject, #[\SensitiveParameter] string $secret): string
    {
        if (!$this->db->isTransactionActive() || $secret === '' || strlen($secret) > 8192) {
            throw new \InvalidArgumentException('Invalid integration credential.');
        }
        $id = $this->db->fetchOne('SELECT id FROM commercial.integration_secrets WHERE scope = ? AND subject = ? FOR UPDATE', [$scope, $subject]);
        $id = is_string($id) ? $id : Uuid::v7()->toRfc4122();
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($secret, $this->context($id, $scope, $subject), $nonce, $this->key);
        $this->db->executeStatement(<<<'SQL'
INSERT INTO commercial.integration_secrets (id, scope, subject, ciphertext) VALUES (?, ?, ?, ?)
ON CONFLICT (id) DO UPDATE SET ciphertext = EXCLUDED.ciphertext, updated_at = now()
SQL, [$id, $scope, $subject, base64_encode($nonce . $ciphertext)]);

        return 'vault:' . $id;
    }

    public function resolve(string $reference, string $scope, string $subject): string
    {
        $id = substr($reference, 6);
        if (!str_starts_with($reference, 'vault:') || !Uuid::isValid($id)) {
            throw new \DomainException('Invalid integration credential reference.');
        }
        $stored = $this->db->fetchOne('SELECT ciphertext FROM commercial.integration_secrets WHERE id = ? AND scope = ? AND subject = ?', [$id, $scope, $subject]);
        $bytes = is_string($stored) ? base64_decode($stored, true) : false;
        $length = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($bytes === false || strlen($bytes) <= $length + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new \DomainException('Integration credential is unavailable.');
        }
        $secret = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes, $length), $this->context($id, $scope, $subject), substr($bytes, 0, $length), $this->key);
        if ($secret === false) {
            throw new \DomainException('Integration credential is unavailable.');
        }

        return $secret;
    }

    private function context(string $id, string $scope, string $subject): string
    {
        return json_encode([$id, $scope, $subject], JSON_THROW_ON_ERROR);
    }
}
