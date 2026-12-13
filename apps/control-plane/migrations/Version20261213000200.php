<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213000200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Enforce WebAuthn identifier length and credential types independently of PostgreSQL regex repetition limits';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE commercial.control_user_passkeys
 DROP CONSTRAINT control_passkey_credential_check,
 ADD CONSTRAINT control_passkey_credential_check CHECK ((
    jsonb_typeof(credential) = 'object'
    AND jsonb_typeof(credential->'publicKeyCredentialId') = 'string'
    AND length(credential->>'publicKeyCredentialId') BETWEEN 1 AND 1364
    AND credential->>'publicKeyCredentialId' ~ '^[A-Za-z0-9_-]+$'
    AND credential->>'type' = 'public-key'
    AND jsonb_typeof(credential->'credentialPublicKey') = 'string'
    AND credential->>'credentialPublicKey' <> ''
    AND jsonb_typeof(credential->'userHandle') = 'string'
    AND credential->>'userHandle' <> ''
    AND jsonb_typeof(credential->'transports') = 'array'
    AND jsonb_typeof(credential->'counter') = 'number'
    AND (credential->>'counter')::bigint BETWEEN 0 AND 4294967295
 ) IS TRUE)
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The previous check does not accept valid WebAuthn credentials.');
    }
}
