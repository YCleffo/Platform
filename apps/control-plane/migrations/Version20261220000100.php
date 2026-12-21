<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind one-time workspace sign-in challenges to the issuing browser session';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE commercial.control_auth_challenges
 DROP CONSTRAINT control_auth_challenge_kind_check,
 ADD COLUMN control_session_id uuid REFERENCES commercial.control_sessions(id) ON DELETE CASCADE,
 ADD CONSTRAINT control_auth_challenge_kind_check CHECK (
   (kind = 'mfa_login' AND control_user_id IS NOT NULL AND control_session_id IS NULL) OR
   (kind = 'passkey_register' AND control_user_id IS NOT NULL AND passkey_id IS NULL AND control_session_id IS NULL) OR
   (kind = 'passkey_login' AND control_user_id IS NULL AND passkey_id IS NULL AND control_session_id IS NULL) OR
   (kind = 'workspace_login' AND control_user_id IS NOT NULL AND passkey_id IS NULL AND control_session_id IS NOT NULL)
 )
SQL);
        $this->addSql('CREATE INDEX control_challenge_session_idx ON commercial.control_auth_challenges (control_session_id) WHERE control_session_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing session bindings would discard authentication history.');
    }
}
