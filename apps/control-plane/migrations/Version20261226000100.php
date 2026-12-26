<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Preserve fiscal registration details and the cash register time zone for payment and refund receipts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE commercial.receipt_fiscal_data (
 receipt_id uuid PRIMARY KEY REFERENCES commercial.receipts(id) ON DELETE RESTRICT,
 registered_at timestamptz,
 offset_minutes smallint,
 storage_number varchar(16),
 document_number varchar(10),
 attribute varchar(10),
 cashbox_receipt_id varchar(200),
 tax_system_code smallint,
 CONSTRAINT fiscal_time_check CHECK ((registered_at IS NULL AND offset_minutes IS NULL)
     OR (registered_at IS NOT NULL AND offset_minutes IS NOT NULL AND offset_minutes BETWEEN -840 AND 840)),
 CONSTRAINT fiscal_storage_check CHECK (storage_number ~ '^[0-9]{16}$'),
 CONSTRAINT fiscal_document_check CHECK (document_number ~ '^[0-9]{1,10}$'),
 CONSTRAINT fiscal_attribute_check CHECK (attribute ~ '^[0-9]{1,10}$'),
 CONSTRAINT fiscal_cashbox_check CHECK (cashbox_receipt_id <> '' AND cashbox_receipt_id !~ '[[:cntrl:]]'),
 CONSTRAINT fiscal_tax_system_check CHECK (tax_system_code BETWEEN 1 AND 6),
 CONSTRAINT fiscal_data_present CHECK (num_nonnulls(registered_at, storage_number, document_number, attribute, cashbox_receipt_id, tax_system_code) > 0),
 UNIQUE (storage_number, document_number)
)
SQL);
        $this->addSql(<<<'SQL'
CREATE FUNCTION commercial.enforce_receipt_fiscal_data() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'fiscal registration is immutable' USING ERRCODE = 'check_violation'; END IF;
 IF NOT EXISTS (SELECT 1 FROM commercial.receipts WHERE id = NEW.receipt_id AND status = 'succeeded' AND external_receipt_id IS NOT NULL)
 THEN RAISE EXCEPTION 'registration requires a confirmed receipt' USING ERRCODE = 'check_violation'; END IF;
 RETURN NEW;
END;
$$
SQL);
        $this->addSql('CREATE TRIGGER receipt_fiscal_data_guard BEFORE INSERT OR UPDATE OR DELETE ON commercial.receipt_fiscal_data FOR EACH ROW EXECUTE FUNCTION commercial.enforce_receipt_fiscal_data()');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing fiscal data would discard confirmed receipt history.');
    }
}
