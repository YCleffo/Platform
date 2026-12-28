<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228000300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Count dead outbox events without scanning published history on every metrics scrape';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE INDEX outbox_dead_idx ON commercial.outbox_events (id) WHERE status = 'dead'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX commercial.outbox_dead_idx');
    }
}
