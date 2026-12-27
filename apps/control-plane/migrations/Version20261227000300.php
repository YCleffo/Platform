<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Require independent financial review for customer refund requests';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE commercial.refunds
 ADD COLUMN requested_by uuid REFERENCES commercial.control_users(id) ON DELETE RESTRICT,
 ADD COLUMN review_status text,
 ADD COLUMN reviewed_by uuid REFERENCES commercial.control_users(id) ON DELETE RESTRICT,
 ADD COLUMN reviewed_at timestamptz,
 ADD CONSTRAINT refunds_review_check CHECK (
  (review_status IS NULL AND requested_by IS NULL AND reviewed_by IS NULL AND reviewed_at IS NULL)
  OR (requested_by IS NOT NULL AND review_status IS NOT NULL AND (
    (review_status='requested' AND status='pending' AND reviewed_by IS NULL AND reviewed_at IS NULL
     AND provider_refund_id IS NULL AND last_attempted_at IS NULL)
    OR (reviewed_by IS NOT NULL AND reviewed_by<>requested_by AND reviewed_at IS NOT NULL
        AND (review_status='approved' OR (review_status='rejected' AND status='canceled'
             AND provider_refund_id IS NULL AND last_attempted_at IS NULL)))
  ))
 )
SQL);
        $this->addSql("CREATE INDEX refunds_requests_idx ON commercial.refunds (created_at, id) WHERE review_status='requested'");
        $this->addSql(<<<'SQL'
CREATE FUNCTION commercial.enforce_refund_review() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_OP='INSERT' THEN
   IF NEW.review_status IN ('approved','rejected') THEN
     RAISE EXCEPTION 'refund decision requires an existing request' USING ERRCODE='check_violation';
   END IF;
 ELSIF NEW.requested_by IS DISTINCT FROM OLD.requested_by OR
   (OLD.review_status IS DISTINCT FROM 'requested' AND
    (OLD.review_status,OLD.reviewed_by,OLD.reviewed_at) IS DISTINCT FROM
    (NEW.review_status,NEW.reviewed_by,NEW.reviewed_at)) THEN
   RAISE EXCEPTION 'refund review is immutable' USING ERRCODE='check_violation';
 END IF;
 RETURN NEW;
END $$
SQL);
        $this->addSql('CREATE TRIGGER refund_review_guard BEFORE INSERT OR UPDATE ON commercial.refunds FOR EACH ROW EXECUTE FUNCTION commercial.enforce_refund_review()');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT EXISTS(SELECT FROM commercial.refunds WHERE review_status IS NOT NULL)'), 'Cannot discard refund requests and review decisions.');
        $this->addSql('DROP TRIGGER refund_review_guard ON commercial.refunds');
        $this->addSql('DROP FUNCTION commercial.enforce_refund_review()');
        $this->addSql('DROP INDEX commercial.refunds_requests_idx');
        $this->addSql('ALTER TABLE commercial.refunds DROP CONSTRAINT refunds_review_check, DROP COLUMN requested_by, DROP COLUMN review_status, DROP COLUMN reviewed_by, DROP COLUMN reviewed_at');
    }
}
