<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226000300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store encrypted integration credentials, published merchant terms and checkout evidence';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE commercial.integration_secrets (
 id uuid PRIMARY KEY,
 scope varchar(64) NOT NULL CHECK (scope ~ '^[a-z][a-z0-9._-]+$'),
 subject varchar(200) NOT NULL CHECK (subject <> '' AND subject !~ '[[:cntrl:]]'),
 ciphertext text NOT NULL CHECK (length(ciphertext) BETWEEN 56 AND 11000 AND ciphertext ~ '^[A-Za-z0-9+/]+={0,2}$'),
 created_at timestamptz NOT NULL DEFAULT now(),
 updated_at timestamptz NOT NULL DEFAULT now(),
 UNIQUE (scope, subject)
)
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE commercial.legal_publications (
 id uuid PRIMARY KEY DEFAULT uuidv7(),
 seller jsonb NOT NULL CHECK (jsonb_typeof(seller) = 'object' AND jsonb_exists_all(seller, ARRAY['name', 'inn', 'ogrn', 'address', 'email', 'phone', 'website'])),
 documents jsonb NOT NULL CHECK (jsonb_typeof(documents) = 'object' AND jsonb_exists_all(documents, ARRAY['ru', 'en'])),
 sha256 char(64) NOT NULL UNIQUE CHECK (sha256 ~ '^[a-f0-9]{64}$'),
 published_by uuid NOT NULL REFERENCES commercial.control_users(id) ON DELETE RESTRICT,
 published_at timestamptz NOT NULL DEFAULT now()
)
SQL);
        $this->addSql('ALTER TABLE commercial.payment_provider_accounts ADD COLUMN legal_publication_id uuid REFERENCES commercial.legal_publications(id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX provider_publication_idx ON commercial.payment_provider_accounts (legal_publication_id) WHERE legal_publication_id IS NOT NULL');
        $this->addSql(<<<'SQL'
CREATE TABLE commercial.checkout_acceptances (
 payment_attempt_id uuid PRIMARY KEY REFERENCES commercial.payment_attempts(id) ON DELETE RESTRICT,
 control_user_id uuid NOT NULL REFERENCES commercial.control_users(id) ON DELETE RESTRICT,
 publication_id uuid NOT NULL REFERENCES commercial.legal_publications(id) ON DELETE RESTRICT,
 accepted_at timestamptz NOT NULL DEFAULT now(),
 recurring_accepted_at timestamptz,
 CONSTRAINT acceptance_recurring_time_check CHECK (recurring_accepted_at IS NULL OR recurring_accepted_at = accepted_at)
)
SQL);
        $this->addSql('CREATE INDEX checkout_acceptance_user_idx ON commercial.checkout_acceptances (control_user_id, accepted_at)');
        $this->addSql('CREATE INDEX checkout_acceptance_publication_idx ON commercial.checkout_acceptances (publication_id)');
        $this->addSql(<<<'SQL'
CREATE FUNCTION commercial.protect_legal_evidence() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 RAISE EXCEPTION 'published legal records are immutable' USING ERRCODE = 'check_violation';
END $$
SQL);
        $this->addSql('CREATE TRIGGER legal_publication_guard BEFORE UPDATE OR DELETE ON commercial.legal_publications FOR EACH ROW EXECUTE FUNCTION commercial.protect_legal_evidence()');
        $this->addSql('CREATE TRIGGER checkout_acceptance_guard BEFORE UPDATE OR DELETE ON commercial.checkout_acceptances FOR EACH ROW EXECUTE FUNCTION commercial.protect_legal_evidence()');
        $this->addSql(<<<'SQL'
CREATE FUNCTION commercial.validate_checkout_acceptance() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NOT EXISTS (
    SELECT 1 FROM commercial.payment_attempts a
    JOIN commercial.payment_provider_accounts p ON p.id = a.provider_account_id
    JOIN commercial.payments pay ON pay.id = a.payment_id
    JOIN commercial.commercial_account_memberships m ON m.commercial_account_id = pay.commercial_account_id
    WHERE a.id = NEW.payment_attempt_id AND a.status = 'pending'
      AND p.legal_publication_id = NEW.publication_id
      AND a.save_payment_method = (NEW.recurring_accepted_at IS NOT NULL)
      AND m.control_user_id = NEW.control_user_id AND m.revoked_at IS NULL
 ) THEN RAISE EXCEPTION 'checkout acceptance is inconsistent' USING ERRCODE = 'check_violation'; END IF;
 RETURN NEW;
END $$
SQL);
        $this->addSql('CREATE TRIGGER checkout_acceptance_insert BEFORE INSERT ON commercial.checkout_acceptances FOR EACH ROW EXECUTE FUNCTION commercial.validate_checkout_acceptance()');
        $this->addSql('ALTER TABLE commercial.payment_attempts ADD COLUMN renewal_method_id uuid REFERENCES commercial.saved_payment_methods(id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX attempt_renewal_method_idx ON commercial.payment_attempts (renewal_method_id) WHERE renewal_method_id IS NOT NULL');
        $this->addSql(<<<'SQL'
CREATE FUNCTION commercial.protect_renewal_method() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_OP = 'UPDATE' AND NEW.renewal_method_id IS DISTINCT FROM OLD.renewal_method_id THEN
    RAISE EXCEPTION 'renewal method is immutable' USING ERRCODE = 'check_violation';
 END IF;
 IF TG_OP = 'INSERT' AND NEW.renewal_method_id IS NOT NULL AND NOT EXISTS (
    SELECT 1 FROM commercial.saved_payment_methods m JOIN commercial.payments p ON p.commercial_account_id = m.commercial_account_id
    WHERE m.id = NEW.renewal_method_id AND m.status = 'active' AND p.id = NEW.payment_id
      AND m.provider_account_id = NEW.provider_account_id AND m.method_type = NEW.method_type AND NEW.save_payment_method IS FALSE
 ) THEN RAISE EXCEPTION 'renewal method mismatch' USING ERRCODE = 'check_violation'; END IF;
 RETURN NEW;
END $$
SQL);
        $this->addSql('CREATE TRIGGER renewal_method_guard BEFORE INSERT OR UPDATE OF renewal_method_id ON commercial.payment_attempts FOR EACH ROW EXECUTE FUNCTION commercial.protect_renewal_method()');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing payment consent and integration credentials would invalidate the financial history.');
    }
}
