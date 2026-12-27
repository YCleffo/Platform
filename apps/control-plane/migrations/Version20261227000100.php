<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rotate bounded provider reconciliation batches by the last check time';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE commercial.payment_attempts ADD COLUMN last_attempted_at timestamptz');
        $this->addSql("CREATE INDEX payment_attempts_reconcile_idx ON commercial.payment_attempts (COALESCE(last_attempted_at, created_at), id) WHERE status='pending' AND provider_payment_id IS NOT NULL");
        $this->addSql("CREATE INDEX refunds_reconcile_idx ON commercial.refunds (COALESCE(last_attempted_at, created_at), id) WHERE status='pending'");
        $this->addSql("CREATE INDEX receipts_reconcile_idx ON commercial.receipts (COALESCE(last_attempted_at, created_at), id) WHERE status='pending'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX commercial.receipts_reconcile_idx');
        $this->addSql('DROP INDEX commercial.refunds_reconcile_idx');
        $this->addSql('DROP INDEX commercial.payment_attempts_reconcile_idx');
        $this->addSql('ALTER TABLE commercial.payment_attempts DROP COLUMN last_attempted_at');
    }
}
