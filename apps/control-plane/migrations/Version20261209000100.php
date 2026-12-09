<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind billing notifications to one confirmed recipient per deployment';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE commercial.billing_notification_recipients (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    deployment_id uuid NOT NULL REFERENCES commercial.deployments(id) ON DELETE RESTRICT,
    owner_user_id uuid NOT NULL REFERENCES commercial.control_users(id) ON DELETE RESTRICT,
    core_organization_id uuid NOT NULL,
    core_account_id uuid NOT NULL,
    granted_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    confirmed_at timestamptz,
    confirmed_after_cursor bigint,
    revoked_at timestamptz,
    CONSTRAINT billing_recipient_confirmation_check CHECK (
        (confirmed_at IS NULL AND confirmed_after_cursor IS NULL) OR
        (confirmed_at IS NOT NULL AND confirmed_after_cursor >= 0 AND confirmed_after_cursor IS NOT NULL)
    )
)
SQL);
        $this->addSql('CREATE UNIQUE INDEX billing_recipient_active_deployment ON commercial.billing_notification_recipients (deployment_id) WHERE revoked_at IS NULL');
        $this->addSql('CREATE INDEX billing_recipient_deployment_idx ON commercial.billing_notification_recipients (deployment_id)');
        $this->addSql('CREATE INDEX billing_recipient_owner_idx ON commercial.billing_notification_recipients (owner_user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE commercial.billing_notification_recipients');
    }
}
