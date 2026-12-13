<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Commercial discoverable passkeys, single-use ceremonies and MFA evidence';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE commercial.control_user_passkeys (
 id uuid PRIMARY KEY DEFAULT uuidv7(),
 control_user_id uuid NOT NULL REFERENCES commercial.control_users(id) ON DELETE RESTRICT,
 label varchar(160),
 credential jsonb NOT NULL,
 created_at timestamptz NOT NULL DEFAULT now(),
 last_used_at timestamptz,
 revoked_at timestamptz,
 CONSTRAINT control_passkey_credential_check CHECK (
   jsonb_typeof(credential) = 'object' AND
   coalesce(credential->>'publicKeyCredentialId', '') ~ '^[A-Za-z0-9_-]{1,1364}$' AND
   coalesce(credential->>'type', '') = 'public-key' AND
   coalesce(credential->>'credentialPublicKey', '') <> '' AND
   coalesce(credential->>'userHandle', '') <> '' AND
   coalesce((credential->>'counter')::bigint, -1) BETWEEN 0 AND 4294967295
 )
)
SQL);
        $this->addSql("CREATE UNIQUE INDEX control_passkey_credential_uidx ON commercial.control_user_passkeys ((credential->>'publicKeyCredentialId'))");
        $this->addSql('CREATE INDEX control_passkey_user_idx ON commercial.control_user_passkeys (control_user_id, created_at)');
        $this->addSql(<<<'SQL'
ALTER TABLE commercial.control_auth_challenges
 DROP CONSTRAINT control_auth_challenge_kind_check,
 ALTER COLUMN control_user_id DROP NOT NULL,
 ADD COLUMN passkey_id uuid REFERENCES commercial.control_user_passkeys(id) ON DELETE RESTRICT,
 ADD CONSTRAINT control_auth_challenge_kind_check CHECK (
   (kind = 'mfa_login' AND control_user_id IS NOT NULL) OR
   (kind = 'passkey_register' AND control_user_id IS NOT NULL AND passkey_id IS NULL) OR
   (kind = 'passkey_login' AND control_user_id IS NULL AND passkey_id IS NULL)
 )
SQL);
        $this->addSql('CREATE INDEX control_challenge_passkey_idx ON commercial.control_auth_challenges (passkey_id) WHERE passkey_id IS NOT NULL');
        $this->addSql(<<<'SQL'
ALTER TABLE commercial.control_sessions
 DROP CONSTRAINT control_sessions_authentication_method_check,
 DROP CONSTRAINT control_sessions_mfa_evidence_check,
 ADD CONSTRAINT control_sessions_authentication_method_check CHECK (
   authentication_method IN ('password','password_totp','password_recovery','passkey','passkey_totp','passkey_recovery')
 ),
 ADD CONSTRAINT control_sessions_mfa_evidence_check CHECK (
   (authentication_method IN ('password','passkey')) = (mfa_authenticated_at IS NULL)
 )
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Downgrade would discard registered credentials and session provenance.');
    }
}
