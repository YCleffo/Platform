<?php

declare(strict_types=1);

namespace ControlPlane\Identity\Security;

use ControlPlane\Identity\Application\AuthFailure;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/** Browser options and server-side verification use exactly the same RP and UV policy. */
final readonly class PasskeyCeremony
{
    private string $host;
    private string $origin;
    private SerializerInterface $serializer;
    private CeremonyStepManagerFactory $factory;

    public function __construct(string $verificationUrl)
    {
        $parts = parse_url($verificationUrl);
        $scheme = $parts['scheme'] ?? '';
        $host = strtolower($parts['host'] ?? '');
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || filter_var($host, FILTER_VALIDATE_IP)
            || isset($parts['user']) || isset($parts['pass']) || ($scheme !== 'https' && !($host === 'localhost' && $scheme === 'http'))) {
            throw new AuthFailure('passkey_unavailable');
        }
        $port = $parts['port'] ?? null;
        $this->host = $host;
        $this->origin = $scheme.'://'.$host.($port && $port !== ($scheme === 'https' ? 443 : 80) ? ':'.$port : '');
        $attestation = AttestationStatementSupportManager::create([NoneAttestationStatementSupport::create()]);
        $this->serializer = (new WebauthnSerializerFactory($attestation))->create();
        $this->factory = new CeremonyStepManagerFactory();
        $this->factory->setAllowedOrigins([$this->origin]);
        $this->factory->setAttestationStatementSupportManager($attestation);
    }

    public function requireOrigin(?string $origin): void
    {
        if ($this->origin !== $origin) {
            throw new AuthFailure('passkey_unavailable');
        }
    }

    /** @param list<string> $excluded */
    public function options(string $challenge, int $ttl, ?string $userId = null, array $excluded = []): string
    {
        $options = $userId === null
            ? $this->request($challenge, $ttl)
            : $this->creation($challenge, $ttl, $userId, $excluded);

        return $this->serializer->serialize($options, 'json');
    }

    /** @return positive-int */
    private function timeout(int $ttl): int
    {
        if ($ttl < 1 || $ttl > 600) {
            throw new AuthFailure('passkey_unavailable');
        }
        return $ttl * 1000;
    }

    private function request(string $challenge, int $ttl): PublicKeyCredentialRequestOptions
    {
        return new PublicKeyCredentialRequestOptions(
            challenge: $challenge, rpId: $this->host, userVerification: 'required', timeout: $this->timeout($ttl),
        );
    }

    /** @param list<string> $excluded */
    private function creation(string $challenge, int $ttl, string $userId, array $excluded = []): PublicKeyCredentialCreationOptions
    {
        $handle = $this->handle($userId);
        $name = 'Commercial '.substr(bin2hex($handle), 0, 12);
        return new PublicKeyCredentialCreationOptions(
            rp: new PublicKeyCredentialRpEntity('Platform Commercial', $this->host),
            user: new PublicKeyCredentialUserEntity($name, $handle, $name),
            challenge: $challenge,
            pubKeyCredParams: [new PublicKeyCredentialParameters('public-key', -7), new PublicKeyCredentialParameters('public-key', -257)],
            authenticatorSelection: new AuthenticatorSelectionCriteria(userVerification: 'required', residentKey: 'required'),
            attestation: 'none',
            excludeCredentials: array_map(static fn(string $id) => new PublicKeyCredentialDescriptor('public-key', Base64UrlSafe::decodeNoPadding($id)), $excluded),
            timeout: $this->timeout($ttl),
        );
    }

    private function handle(string $userId): string
    {
        return hash('sha256', 'platform/commercial/passkeys/'.$userId, true);
    }

    /** @param array<string, mixed> $value */
    public function parse(array $value, bool $register): PublicKeyCredential
    {
        try {
            $json = json_encode($value, JSON_THROW_ON_ERROR);
            if (strlen($json) > 32768 || ($value['type'] ?? null) !== 'public-key' || !is_string($value['id'] ?? null)
                || $value['id'] !== ($value['rawId'] ?? null) || !preg_match('/^[a-zA-Z0-9_-]{1,1364}$/D', $value['id'])) {
                throw new \InvalidArgumentException();
            }
            $key = $this->serializer->deserialize($json, PublicKeyCredential::class, 'json');
            $client = $key->response->clientDataJSON;
            if ($client->type !== ($register ? 'webauthn.create' : 'webauthn.get') || $client->crossOrigin
                || $client->topOrigin !== null || $client->origin !== $this->origin || strlen($client->challenge) !== 32
                || $value['id'] !== Base64UrlSafe::encodeUnpadded($key->rawId)) {
                throw new \InvalidArgumentException();
            }
            return $key;
        } catch (\Throwable) {
            throw new AuthFailure($register ? 'passkey_invalid' : 'invalid_credentials');
        }
    }

    public function register(PublicKeyCredential $key, string $userId, int $ttl): string
    {
        try {
            $response = $key->response;
            if (!$response instanceof AuthenticatorAttestationResponse) {
                throw new \InvalidArgumentException();
            }
            $record = AuthenticatorAttestationResponseValidator::create($this->factory->creationCeremony())->check(
                $response, $this->creation($response->clientDataJSON->challenge, $ttl, $userId), $this->host,
            );
            if (!hash_equals($record->publicKeyCredentialId, $key->rawId)) {
                throw new \InvalidArgumentException();
            }
            $record->transports = array_values(array_unique(array_filter($record->transports, static fn($value) => in_array(
                $value, ['internal', 'usb', 'ble', 'hybrid', 'nfc', 'smart-card'], true,
            ))));
            return $this->serializer->serialize($record, 'json');
        } catch (\Throwable) {
            throw new AuthFailure('passkey_invalid');
        }
    }

    public function authenticate(PublicKeyCredential $key, string $userId, string $stored, int $ttl): string
    {
        try {
            $record = $this->serializer->deserialize($stored, CredentialRecord::class, 'json');
            $response = $key->response;
            if (!$response instanceof AuthenticatorAssertionResponse || $response->userHandle === null
                || !hash_equals($this->handle($userId), $response->userHandle)
                || !hash_equals($record->publicKeyCredentialId, $key->rawId)) {
                throw new \InvalidArgumentException();
            }
            $updated = AuthenticatorAssertionResponseValidator::create($this->factory->requestCeremony())->check(
                $record, $response, $this->request($response->clientDataJSON->challenge, $ttl), $this->host, $response->userHandle,
            );
            return $this->serializer->serialize($updated, 'json');
        } catch (\Throwable) {
            throw new AuthFailure('invalid_credentials');
        }
    }
}
