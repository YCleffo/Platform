<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228000600 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep refund absence checks separate from the dispatch and lookup clocks';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE commercial.refunds ADD COLUMN missing_check_after timestamptz');
        $this->addSql(<<<'SQL'
CREATE FUNCTION commercial.guard_refund_dispatch_deadline() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF OLD.missing_check_after IS NOT NULL AND
    (NEW.missing_check_after IS NULL OR NEW.missing_check_after < OLD.missing_check_after) THEN
   RAISE EXCEPTION 'refund dispatch deadline cannot move backwards' USING ERRCODE='check_violation';
 END IF;
 RETURN NEW;
END $$
SQL);
        $this->addSql('CREATE TRIGGER refund_dispatch_deadline_guard BEFORE UPDATE OF missing_check_after ON commercial.refunds FOR EACH ROW EXECUTE FUNCTION commercial.guard_refund_dispatch_deadline()');
        // Old attempts mixed POSTs and reads. An interrupted replay could be later than the
        // recorded attempt, up to the original dispatch deadline or this upgrade, whichever came first.
        $this->addSql(<<<'SQL'
UPDATE commercial.refunds
SET missing_check_after=GREATEST(last_attempted_at, LEAST(now(), COALESCE(reviewed_at,created_at)+interval '24 hours'))+interval '24 hours'
WHERE status='pending' AND provider_refund_id IS NULL AND last_attempted_at IS NOT NULL
SQL);
        // Doctrine upgrades the entire batch in one transaction. Validate the migrated
        // snapshots before any subsequent migration takes a schema lock on refunds.
        $this->addSql('SET CONSTRAINTS commercial.refund_snapshot_check IMMEDIATE');
        $this->addSql('SET CONSTRAINTS commercial.refund_snapshot_check DEFERRED');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne("SELECT EXISTS(SELECT FROM commercial.refunds
            WHERE missing_check_after IS NOT NULL AND status='pending' AND provider_refund_id IS NULL)"),
            'Cannot discard unconfirmed refund dispatch deadlines.');
        $this->addSql('DROP TRIGGER refund_dispatch_deadline_guard ON commercial.refunds');
        $this->addSql('DROP FUNCTION commercial.guard_refund_dispatch_deadline()');
        $this->addSql('ALTER TABLE commercial.refunds DROP COLUMN missing_check_after');
    }
}
