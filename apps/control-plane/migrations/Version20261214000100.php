<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist personal interface preferences for Commercial users';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE commercial.control_users ADD COLUMN interface_preferences jsonb NOT NULL DEFAULT '{}'::jsonb");
        $this->addSql("ALTER TABLE commercial.control_users ADD CONSTRAINT control_users_interface_preferences_check CHECK (jsonb_typeof(interface_preferences) = 'object' AND octet_length(interface_preferences::text) <= 16384)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE commercial.control_users DROP COLUMN interface_preferences');
    }
}
