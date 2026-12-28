<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228000500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Locate late provider conflicts without scanning unrelated Commercial audit events';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE INDEX audit_late_refund_conflict_idx ON commercial.audit_events (commercial_account_id, resource_id)
WHERE action='refund.late_provider_conflict' AND resource_type='refund' AND outcome='failure'
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX commercial.audit_late_refund_conflict_idx');
    }
}
