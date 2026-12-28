<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228000700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep late provider confirmations and link settlements to immutable closed refunds';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE commercial.refund_late_conflicts (
 id uuid PRIMARY KEY DEFAULT uuidv7(),
 refund_id uuid NOT NULL REFERENCES commercial.refunds(id) ON DELETE RESTRICT,
 provider_refund_id varchar(200),
 observed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 CONSTRAINT refund_late_reference_check CHECK (provider_refund_id IS NULL OR
   (btrim(provider_refund_id) <> '' AND provider_refund_id !~ '[[:cntrl:]]')),
 UNIQUE NULLS NOT DISTINCT (refund_id,provider_refund_id)
)
SQL);
        $this->addSql('CREATE TRIGGER refund_late_evidence_immutable BEFORE UPDATE OR DELETE ON commercial.refund_late_conflicts FOR EACH ROW EXECUTE FUNCTION commercial.reject_mutation()');
        $this->addSql(<<<'SQL'
ALTER TABLE commercial.refunds
 ADD COLUMN settles_refund_id uuid REFERENCES commercial.refunds(id) ON DELETE RESTRICT,
 ADD COLUMN settled_by uuid REFERENCES commercial.control_users(id) ON DELETE RESTRICT,
 ADD CONSTRAINT refunds_settlement_identity CHECK (
   (settles_refund_id IS NULL AND settled_by IS NULL) OR
   (settles_refund_id IS NOT NULL AND settled_by IS NOT NULL AND settles_refund_id<>id
      AND review_status IS NULL AND status IN ('pending','succeeded'))
 )
SQL);
        $this->addSql('CREATE UNIQUE INDEX refunds_single_late_settlement_idx ON commercial.refunds(settles_refund_id) WHERE settles_refund_id IS NOT NULL');
        $this->addSql("CREATE INDEX refunds_missing_idx ON commercial.refunds(payment_id,id) WHERE status='canceled' AND last_error_code='provider_refund_not_found'");
        $this->addSql('CREATE TRIGGER refund_settlement_identity_immutable BEFORE UPDATE OF settles_refund_id,settled_by ON commercial.refunds FOR EACH ROW WHEN ((OLD.settles_refund_id,OLD.settled_by) IS DISTINCT FROM (NEW.settles_refund_id,NEW.settled_by)) EXECUTE FUNCTION commercial.reject_mutation()');
        // The normal refund and item guards require a pending parent during insertion.
        // A correction must settle before commit and can never enter a dispatch queue.
        $this->addSql(<<<'SQL'
CREATE FUNCTION commercial.validate_refund_settlement() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NOT EXISTS (
   SELECT FROM commercial.refunds s JOIN commercial.refunds original ON original.id=s.settles_refund_id
   JOIN commercial.refund_late_conflicts evidence ON evidence.refund_id=original.id
   WHERE s.id=NEW.id AND s.status='succeeded' AND s.provider_refund_id IS NOT NULL
     AND original.status='canceled' AND original.last_error_code='provider_refund_not_found'
     AND original.provider_refund_id IS NULL AND original.requested_by IS DISTINCT FROM s.settled_by
     AND (original.payment_id,original.provider_account_id,original.amount_minor,original.currency)
         =(s.payment_id,s.provider_account_id,s.amount_minor,s.currency)
     AND (evidence.provider_refund_id IS NULL OR evidence.provider_refund_id=s.provider_refund_id)
     AND NOT EXISTS (SELECT FROM commercial.refund_late_conflicts conflicting
        WHERE conflicting.refund_id=original.id AND conflicting.provider_refund_id<>s.provider_refund_id)
     AND NOT EXISTS (SELECT FROM commercial.external_compensation_attestations a
        WHERE a.payment_id=s.payment_id AND a.status IN ('proposed','approved'))
 ) OR EXISTS (
   SELECT invoice_line_id,quantity,unit_amount_minor,total_minor,vat_code,payment_subject,payment_mode
   FROM commercial.refund_items WHERE refund_id=NEW.settles_refund_id
   EXCEPT
   SELECT invoice_line_id,quantity,unit_amount_minor,total_minor,vat_code,payment_subject,payment_mode
   FROM commercial.refund_items WHERE refund_id=NEW.id
 ) THEN
   RAISE EXCEPTION 'late refund settlement lacks matching evidence' USING ERRCODE='check_violation';
 END IF;
 RETURN NULL;
END $$
SQL);
        $this->addSql('CREATE CONSTRAINT TRIGGER refund_settlement_check AFTER INSERT ON commercial.refunds DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.settles_refund_id IS NOT NULL) EXECUTE FUNCTION commercial.validate_refund_settlement()');
        // Older audit records prove the conflict, but do not contain a provider reference.
        $this->addSql(<<<'SQL'
INSERT INTO commercial.refund_late_conflicts(refund_id,observed_at)
SELECT r.id,min(e.occurred_at)
FROM commercial.audit_events e JOIN commercial.refunds r
  ON r.commercial_account_id=e.commercial_account_id AND r.id::text=e.resource_id
WHERE e.action='refund.late_provider_conflict' AND e.resource_type='refund' AND e.outcome='failure'
  AND r.status='canceled' AND r.last_error_code='provider_refund_not_found'
GROUP BY r.id
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT EXISTS(SELECT FROM commercial.refund_late_conflicts)'),
            'Cannot discard late refund evidence.');
        $this->addSql('DROP TRIGGER refund_settlement_check ON commercial.refunds');
        $this->addSql('DROP FUNCTION commercial.validate_refund_settlement()');
        $this->addSql('DROP TRIGGER refund_settlement_identity_immutable ON commercial.refunds');
        $this->addSql('DROP INDEX commercial.refunds_missing_idx');
        $this->addSql('ALTER TABLE commercial.refunds DROP COLUMN settles_refund_id, DROP COLUMN settled_by');
        $this->addSql('DROP TABLE commercial.refund_late_conflicts');
    }
}
