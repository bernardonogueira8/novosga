<?php

declare(strict_types=1);

/*
 * This file is part of the NovoSGA project.
 *
 * (c) Rogerio Lino <rogeriolino@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\AbortMigration;

/**
 * Expands clientes.nome to support full Brazilian patient names.
 */
final class Version20261211000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Expands clientes.nome column length from 60 to 150 characters';
    }

    public function up(Schema $schema): void
    {
        if ($this->platform instanceof MySQLPlatform) {
            $this->addSql('ALTER TABLE clientes MODIFY nome VARCHAR(150) NOT NULL');
        } elseif ($this->platform instanceof PostgreSQLPlatform) {
            $this->addSql('ALTER TABLE clientes ALTER COLUMN nome TYPE VARCHAR(150)');
        } else {
            throw new AbortMigration(
                sprintf('Unsupported database platform: %s', get_class($this->platform))
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($this->platform instanceof MySQLPlatform) {
            $this->addSql('ALTER TABLE clientes MODIFY nome VARCHAR(60) NOT NULL');
        } elseif ($this->platform instanceof PostgreSQLPlatform) {
            $this->addSql('ALTER TABLE clientes ALTER COLUMN nome TYPE VARCHAR(60)');
        } else {
            throw new AbortMigration(
                sprintf('Unsupported database platform: %s', get_class($this->platform))
            );
        }
    }
}
