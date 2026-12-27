<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store only explicit public explanations for rejected refund requests';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE commercial.refunds
 ADD COLUMN customer_rejection_reason text,
 ADD CONSTRAINT refunds_customer_rejection_reason_check CHECK (
    customer_rejection_reason IS NULL OR (
        review_status IS NOT DISTINCT FROM 'rejected' AND status='canceled'
        AND char_length(customer_rejection_reason) BETWEEN 1 AND 500
        AND customer_rejection_reason ~ '[^[:space:]]'
        AND customer_rejection_reason !~ '[[:cntrl:]]'
    )
 )
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT EXISTS(SELECT FROM commercial.refunds WHERE customer_rejection_reason IS NOT NULL)'), 'Cannot discard public refund rejection explanations.');
        $this->addSql('ALTER TABLE commercial.refunds DROP COLUMN customer_rejection_reason');
    }
}
