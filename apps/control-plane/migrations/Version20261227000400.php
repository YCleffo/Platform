<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retain a verified, non-final merchant reference until payment reconciliation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE commercial.payment_attempts
 ADD COLUMN observed_provider_payment_id varchar(200),
 ADD CONSTRAINT payment_attempts_observation_check CHECK (
   observed_provider_payment_id IS NULL OR (
     btrim(observed_provider_payment_id) <> '' AND observed_provider_payment_id !~ '[[:cntrl:]]'
     AND provider_payment_id IS NULL AND status='pending' AND reconciliation_status IS NOT NULL
     AND lookup_cursor IS NULL AND lookup_match IS NULL
   )
 )
SQL);
        $this->addSql(<<<'SQL'
CREATE UNIQUE INDEX payment_attempts_merchant_reference_uidx ON commercial.payment_attempts
 (provider_account_id, COALESCE(provider_payment_id, observed_provider_payment_id))
 WHERE provider_payment_id IS NOT NULL OR observed_provider_payment_id IS NOT NULL
SQL);
        $this->addSql('DROP INDEX commercial.payment_attempts_provider_payment_uidx');
        $this->addSql(<<<'SQL'
CREATE FUNCTION commercial.protect_observed_payment() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF OLD.observed_provider_payment_id IS NOT NULL
    AND COALESCE(NEW.provider_payment_id, NEW.observed_provider_payment_id) IS DISTINCT FROM OLD.observed_provider_payment_id THEN
   RAISE EXCEPTION 'observed payment must be reconciled with the same provider reference' USING ERRCODE = 'check_violation';
 END IF;
 RETURN NEW;
END $$
SQL);
        $this->addSql('CREATE TRIGGER payment_observation_guard BEFORE UPDATE OF observed_provider_payment_id,provider_payment_id ON commercial.payment_attempts FOR EACH ROW EXECUTE FUNCTION commercial.protect_observed_payment()');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('LOCK TABLE commercial.payment_attempts IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
DO $$
BEGIN
 IF EXISTS (SELECT 1 FROM commercial.payment_attempts WHERE observed_provider_payment_id IS NOT NULL) THEN
   RAISE EXCEPTION 'Reconcile observed payments before downgrading.';
 END IF;
END $$
SQL);
        $this->addSql('CREATE UNIQUE INDEX payment_attempts_provider_payment_uidx ON commercial.payment_attempts (provider_account_id, provider_payment_id) WHERE provider_payment_id IS NOT NULL');
        $this->addSql('DROP INDEX commercial.payment_attempts_merchant_reference_uidx');
        $this->addSql('DROP TRIGGER payment_observation_guard ON commercial.payment_attempts');
        $this->addSql('DROP FUNCTION commercial.protect_observed_payment()');
        $this->addSql('ALTER TABLE commercial.payment_attempts DROP CONSTRAINT payment_attempts_observation_check, DROP COLUMN observed_provider_payment_id');
    }
}
