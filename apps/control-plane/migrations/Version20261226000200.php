<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226000200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind payment methods to their provider and protect the checkout choice and fiscal policy';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE commercial.payment_provider_accounts
 DROP CONSTRAINT payment_provider_accounts_receipt_check,
 ADD COLUMN enabled_methods jsonb,
 ADD COLUMN tax_system_code smallint,
 ADD COLUMN verified_at timestamptz,
 ADD COLUMN test_mode boolean,
 ADD COLUMN fiscal_provider varchar(100),
 ADD COLUMN revision integer NOT NULL DEFAULT 1,
 ADD CONSTRAINT provider_revision_check CHECK (revision > 0),
 ADD CONSTRAINT provider_methods_check CHECK (enabled_methods IS NULL OR
    (jsonb_typeof(enabled_methods) = 'array' AND enabled_methods <> '[]'::jsonb
     AND NOT jsonb_path_exists(enabled_methods, '$[*] ? (@.type() != "string")'))),
 ADD CONSTRAINT provider_tax_system_check CHECK (tax_system_code BETWEEN 1 AND 6),
 ADD CONSTRAINT provider_verification_check CHECK (
    (verified_at IS NULL AND test_mode IS NULL AND fiscal_provider IS NULL)
    OR (verified_at IS NOT NULL AND test_mode IS NOT NULL AND fiscal_provider IS NOT NULL
       AND enabled_methods IS NOT NULL AND external_account_id IS NOT NULL AND receipt_mode <> 'disabled')),
 ADD CONSTRAINT payment_provider_accounts_receipt_check CHECK (
    (receipt_mode = 'disabled' AND receipt_vat_code IS NULL AND receipt_payment_subject IS NULL AND receipt_payment_mode IS NULL AND tax_system_code IS NULL)
    OR (receipt_mode = provider_code AND receipt_mode <> 'disabled' AND receipt_vat_code IS NOT NULL AND receipt_vat_code BETWEEN 1 AND 12
       AND receipt_payment_subject IS NOT NULL AND receipt_payment_subject ~ '^[a-z0-9]+([._-][a-z0-9]+)*$'
       AND receipt_payment_mode IS NOT NULL AND receipt_payment_mode ~ '^[a-z0-9]+([._-][a-z0-9]+)*$'))
SQL);
        $this->addSql('ALTER TABLE commercial.payment_attempts ADD COLUMN save_payment_method boolean');
        $this->addSql(<<<'SQL'
CREATE FUNCTION commercial.protect_checkout_choice() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.save_payment_method IS DISTINCT FROM OLD.save_payment_method THEN
    RAISE EXCEPTION 'checkout choice is immutable' USING ERRCODE = 'check_violation';
 END IF;
 RETURN NEW;
END $$
SQL);
        $this->addSql('CREATE TRIGGER checkout_choice_guard BEFORE UPDATE OF save_payment_method ON commercial.payment_attempts FOR EACH ROW EXECUTE FUNCTION commercial.protect_checkout_choice()');
        $this->addSql(<<<'SQL'
CREATE OR REPLACE FUNCTION commercial.enforce_receipt_contract() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE p record; a record; pa record; rf record;
BEGIN
 IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'receipts are historical and cannot be deleted' USING ERRCODE = 'check_violation'; END IF;
 IF TG_OP = 'UPDATE' THEN
   IF (NEW.payment_id, NEW.invoice_id, NEW.commercial_account_id, NEW.payment_attempt_id, NEW.refund_id, NEW.provider_account_id, NEW.receipt_type, NEW.provider_request_key, NEW.amount_minor, NEW.currency, NEW.customer_email, NEW.customer_name, NEW.vat_code, NEW.payment_subject, NEW.payment_mode, NEW.created_at)
      IS DISTINCT FROM (OLD.payment_id, OLD.invoice_id, OLD.commercial_account_id, OLD.payment_attempt_id, OLD.refund_id, OLD.provider_account_id, OLD.receipt_type, OLD.provider_request_key, OLD.amount_minor, OLD.currency, OLD.customer_email, OLD.customer_name, OLD.vat_code, OLD.payment_subject, OLD.payment_mode, OLD.created_at) THEN RAISE EXCEPTION 'receipt financial identity is immutable' USING ERRCODE = 'check_violation'; END IF;
   IF OLD.external_receipt_id IS NOT NULL AND NEW.external_receipt_id IS DISTINCT FROM OLD.external_receipt_id THEN RAISE EXCEPTION 'provider receipt reference is immutable' USING ERRCODE = 'check_violation'; END IF;
   IF NEW.status <> OLD.status AND NOT (OLD.status = 'pending' AND NEW.status IN ('succeeded','canceled')) THEN RAISE EXCEPTION 'invalid receipt status transition' USING ERRCODE = 'check_violation'; END IF;
   IF OLD.status IN ('succeeded','canceled') AND NEW IS DISTINCT FROM OLD THEN RAISE EXCEPTION 'terminal receipt is immutable' USING ERRCODE = 'check_violation'; END IF;
 END IF;
 SELECT * INTO p FROM commercial.payments WHERE id = NEW.payment_id;
 SELECT * INTO pa FROM commercial.payment_provider_accounts WHERE id = NEW.provider_account_id;
 IF p.status IS DISTINCT FROM 'succeeded' OR p.invoice_id IS DISTINCT FROM NEW.invoice_id OR p.commercial_account_id IS DISTINCT FROM NEW.commercial_account_id OR p.currency IS DISTINCT FROM NEW.currency THEN RAISE EXCEPTION 'receipt must match succeeded payment' USING ERRCODE = 'check_violation'; END IF;
 IF NEW.receipt_type = 'payment' THEN
   SELECT * INTO a FROM commercial.payment_attempts WHERE id = NEW.payment_attempt_id;
   IF p.amount_minor IS DISTINCT FROM NEW.amount_minor OR a.status IS DISTINCT FROM 'succeeded' OR a.payment_id IS DISTINCT FROM NEW.payment_id OR a.provider_account_id IS DISTINCT FROM NEW.provider_account_id OR a.provider_payment_id IS NULL THEN RAISE EXCEPTION 'payment receipt requires succeeded provider attempt' USING ERRCODE = 'check_violation'; END IF;
 ELSE
   SELECT * INTO rf FROM commercial.refunds WHERE id = NEW.refund_id;
   IF rf.status IS DISTINCT FROM 'succeeded' OR rf.payment_id IS DISTINCT FROM NEW.payment_id OR rf.commercial_account_id IS DISTINCT FROM NEW.commercial_account_id OR rf.provider_account_id IS DISTINCT FROM NEW.provider_account_id OR rf.amount_minor IS DISTINCT FROM NEW.amount_minor OR rf.currency IS DISTINCT FROM NEW.currency OR rf.provider_refund_id IS NULL THEN RAISE EXCEPTION 'refund receipt requires succeeded authoritative refund' USING ERRCODE = 'check_violation'; END IF;
 END IF;
 IF TG_OP = 'INSERT' AND (pa.receipt_mode = 'disabled' OR pa.receipt_mode IS DISTINCT FROM pa.provider_code OR pa.receipt_vat_code IS DISTINCT FROM NEW.vat_code OR pa.receipt_payment_subject IS DISTINCT FROM NEW.payment_subject OR pa.receipt_payment_mode IS DISTINCT FROM NEW.payment_mode) THEN RAISE EXCEPTION 'receipt fiscal configuration mismatch' USING ERRCODE = 'check_violation'; END IF;
 RETURN NEW;
END $$
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing the checkout choice would discard the original payment request.');
    }
}
