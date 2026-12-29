<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Psr\Log\NullLogger;

final class Version20261229000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retire empty license and release requirement tables without touching deployment entitlements';
    }

    public function up(Schema $schema): void
    {
        // Check and drop under the same locks, including on an upgrade from a previous installation.
        $this->addSql(<<<'SQL'
            LOCK TABLE commercial.licenses, commercial.maintenance_contracts, commercial.license_installations,
                commercial.issued_entitlement_documents, commercial.release_entitlements IN ACCESS EXCLUSIVE MODE
            SQL);
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                -- A policy hiding records must never be treated as proof of emptiness.
                SET LOCAL row_security = off;
                IF EXISTS (SELECT FROM commercial.licenses)
                    OR EXISTS (SELECT FROM commercial.maintenance_contracts)
                    OR EXISTS (SELECT FROM commercial.license_installations)
                    OR EXISTS (SELECT FROM commercial.issued_entitlement_documents)
                    OR EXISTS (SELECT FROM commercial.release_entitlements)
                THEN
                    RAISE EXCEPTION 'License or release history requires review before upgrade';
                END IF;
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE commercial.issued_entitlement_documents, commercial.license_installations,
                commercial.maintenance_contracts, commercial.licenses, commercial.release_entitlements RESTRICT
            SQL);
        $this->addSql(<<<'SQL'
            DROP FUNCTION commercial.enforce_license_installation_limit(),
                commercial.enforce_license_limit_update(), commercial.enforce_release_child() RESTRICT
            SQL);
    }

    public function down(Schema $schema): void
    {
        // Both immutable migrations end with the retired objects. Reuse those definitions
        // without replaying the signing key or release DDL against populated tables.
        foreach ([
            Version20260924000400::class => 'CREATE TABLE commercial.licenses (',
            Version20260924000500::class => 'CREATE TABLE commercial.release_entitlements (',
        ] as $version => $firstStatement) {
            $original = new $version($this->connection, new NullLogger());
            $original->up($schema);
            $restore = false;
            foreach ($original->getSql() as $query) {
                $restore = $restore || str_starts_with($query->getStatement(), $firstStatement);
                if ($restore) {
                    $this->addSql($query->getStatement(), $query->getParameters(), $query->getTypes());
                }
            }
            $this->abortIf(!$restore, 'Cannot locate the historical license or release definitions.');
        }
    }
}
