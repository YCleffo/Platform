<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226000400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Configure public statistics providers and record consent with the published terms';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE commercial.site_analytics_providers (
 provider_code varchar(24) PRIMARY KEY CHECK (provider_code ~ '^[a-z][a-z0-9_]*$'),
 counter_id varchar(64) NOT NULL CHECK (counter_id ~ '^[a-zA-Z0-9_-]+$'),
 property_id varchar(64) CHECK (property_id ~ '^[a-zA-Z0-9_-]+$'),
 report_secret_ref varchar(60) CHECK (report_secret_ref ~ '^vault:[0-9a-f-]{36}$'),
 publication_id uuid NOT NULL REFERENCES commercial.legal_publications(id) ON DELETE RESTRICT,
 revision integer NOT NULL CHECK (revision > 0),
 enabled boolean NOT NULL,
 updated_at timestamptz NOT NULL DEFAULT now()
)
SQL);
        $this->addSql('CREATE INDEX analytics_publication_idx ON commercial.site_analytics_providers (publication_id)');
        $this->addSql(<<<'SQL'
CREATE TABLE commercial.site_analytics_consents (
 consent_hash char(64) PRIMARY KEY CHECK (consent_hash ~ '^[a-f0-9]{64}$'),
 provider_code varchar(24) NOT NULL REFERENCES commercial.site_analytics_providers(provider_code) ON DELETE RESTRICT,
 counter_id varchar(64) NOT NULL,
 revision integer NOT NULL CHECK (revision > 0),
 publication_id uuid NOT NULL REFERENCES commercial.legal_publications(id) ON DELETE RESTRICT,
 granted_at timestamptz NOT NULL DEFAULT now(),
 expires_at timestamptz NOT NULL DEFAULT now() + interval '1 year',
 withdrawn_at timestamptz,
 CONSTRAINT analytics_consent_term_check CHECK (expires_at > granted_at AND (withdrawn_at IS NULL OR withdrawn_at >= granted_at))
)
SQL);
        $this->addSql('CREATE INDEX analytics_consent_publication_idx ON commercial.site_analytics_consents (publication_id)');
        $this->addSql('CREATE INDEX analytics_consent_expiry_idx ON commercial.site_analytics_consents (expires_at)');
        $this->addSql(<<<'SQL'
CREATE FUNCTION commercial.protect_site_consent() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_OP = 'UPDATE' AND (OLD.withdrawn_at IS NOT NULL OR NEW.withdrawn_at IS NULL
     OR (NEW.consent_hash, NEW.provider_code, NEW.counter_id, NEW.revision, NEW.publication_id, NEW.granted_at, NEW.expires_at)
     IS DISTINCT FROM (OLD.consent_hash, OLD.provider_code, OLD.counter_id, OLD.revision, OLD.publication_id, OLD.granted_at, OLD.expires_at))
 THEN RAISE EXCEPTION 'only withdrawal of consent is allowed' USING ERRCODE = 'check_violation'; END IF;
 IF TG_OP = 'INSERT' AND NOT EXISTS (
    SELECT 1 FROM commercial.site_analytics_providers p WHERE p.provider_code = NEW.provider_code
      AND p.counter_id = NEW.counter_id AND p.publication_id = NEW.publication_id AND p.revision = NEW.revision AND p.enabled
 ) THEN RAISE EXCEPTION 'the counter configuration has changed' USING ERRCODE = 'check_violation'; END IF;
 RETURN NEW;
END $$
SQL);
        $this->addSql('CREATE TRIGGER analytics_consent_guard BEFORE INSERT OR UPDATE ON commercial.site_analytics_consents FOR EACH ROW EXECUTE FUNCTION commercial.protect_site_consent()');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing analytics consent records would discard consent history.');
    }
}
