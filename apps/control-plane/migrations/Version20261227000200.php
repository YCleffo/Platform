<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist discovery of payment attempts whose provider response was lost';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE commercial.payment_attempts
 ADD COLUMN reconciliation_status text,
 ADD COLUMN lookup_cursor text,
 ADD COLUMN lookup_match text,
 ADD CONSTRAINT payment_attempts_lookup_check CHECK (
   (reconciliation_status IS NULL AND lookup_cursor IS NULL AND lookup_match IS NULL)
   OR (status='pending' AND provider_payment_id IS NULL AND reconciliation_status IS NOT NULL
      AND reconciliation_status IN ('pending_reconciliation','manual_review')
      AND (lookup_cursor IS NULL OR length(lookup_cursor) BETWEEN 1 AND 4096)
      AND (lookup_match IS NULL OR lookup_cursor IS NOT NULL))
 )
SQL);
        $this->addSql("CREATE INDEX payment_attempts_unbound_idx ON commercial.payment_attempts (COALESCE(last_attempted_at, created_at), id) WHERE status='pending' AND provider_payment_id IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX commercial.payment_attempts_unbound_idx');
        $this->addSql('ALTER TABLE commercial.payment_attempts DROP CONSTRAINT payment_attempts_lookup_check, DROP COLUMN lookup_match, DROP COLUMN lookup_cursor, DROP COLUMN reconciliation_status');
    }
}
