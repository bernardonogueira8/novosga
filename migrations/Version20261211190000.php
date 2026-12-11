<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds caller professional name, profile (perfil), and department to `painel_senha`.
 */
final class Version20261211190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add nome_usuario, perfil_usuario, and departamento columns to painel_senha';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('painel_senha');

        if (!$table->hasColumn('nome_usuario')) {
            $table->addColumn('nome_usuario', 'string', ['length' => 120, 'notnull' => false]);
        }
        if (!$table->hasColumn('perfil_usuario')) {
            $table->addColumn('perfil_usuario', 'string', ['length' => 80, 'notnull' => false]);
        }
        if (!$table->hasColumn('departamento')) {
            $table->addColumn('departamento', 'string', ['length' => 100, 'notnull' => false]);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('painel_senha');

        if ($table->hasColumn('departamento')) {
            $table->dropColumn('departamento');
        }
        if ($table->hasColumn('perfil_usuario')) {
            $table->dropColumn('perfil_usuario');
        }
        if ($table->hasColumn('nome_usuario')) {
            $table->dropColumn('nome_usuario');
        }
    }
}
