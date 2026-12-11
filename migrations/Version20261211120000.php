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

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Creates agenda_turnos and agenda_fechamentos (Detailed Scheduling, phase 2).
 */
final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Creates agenda_turnos and agenda_fechamentos tables';
    }

    public function up(Schema $schema): void
    {
        $turnos = $schema->createTable('agenda_turnos');
        $turnos->addColumn('id', 'integer', ['autoincrement' => true]);
        $turnos->addColumn('unidade_id', 'integer');
        $turnos->addColumn('servico_id', 'integer');
        $turnos->addColumn('local_id', 'integer', ['notnull' => false]);
        $turnos->addColumn('nome', 'string', ['length' => 60]);
        $turnos->addColumn('dias_semana', 'json');
        $turnos->addColumn('hora_inicio', 'time');
        $turnos->addColumn('hora_fim', 'time');
        $turnos->addColumn('total_vagas', 'integer');
        $turnos->addColumn('ativo', 'boolean', ['default' => true]);
        $turnos->addColumn('created_at', 'datetime_immutable');
        $turnos->addColumn('updated_at', 'datetime_immutable', ['notnull' => false]);
        $turnos->addColumn('deleted_at', 'datetime_immutable', ['notnull' => false]);
        $turnos->setPrimaryKey(['id']);
        $turnos->addIndex(['unidade_id', 'servico_id'], 'idx_agenda_turnos_unidade_servico');
        $turnos->addForeignKeyConstraint('unidades', ['unidade_id'], ['id']);
        $turnos->addForeignKeyConstraint('servicos', ['servico_id'], ['id']);
        $turnos->addForeignKeyConstraint('locais', ['local_id'], ['id']);

        $fech = $schema->createTable('agenda_fechamentos');
        $fech->addColumn('id', 'integer', ['autoincrement' => true]);
        $fech->addColumn('unidade_id', 'integer', ['notnull' => false]);
        $fech->addColumn('servico_id', 'integer', ['notnull' => false]);
        $fech->addColumn('turno_id', 'integer', ['notnull' => false]);
        $fech->addColumn('usuario_criacao_id', 'integer', ['notnull' => false]);
        $fech->addColumn('data_inicio', 'date');
        $fech->addColumn('data_fim', 'date');
        $fech->addColumn('abrangencia', 'string', ['length' => 30]);
        $fech->addColumn('hora_inicio', 'time', ['notnull' => false]);
        $fech->addColumn('hora_fim', 'time', ['notnull' => false]);
        $fech->addColumn('motivo_tipo', 'string', ['length' => 30]);
        $fech->addColumn('motivo_outros', 'string', ['length' => 255, 'notnull' => false]);
        $fech->addColumn('observacao', 'string', ['length' => 255, 'notnull' => false]);
        $fech->addColumn('origem', 'string', ['length' => 30]);
        $fech->addColumn('created_at', 'datetime_immutable');
        $fech->addColumn('updated_at', 'datetime_immutable', ['notnull' => false]);
        $fech->addColumn('deleted_at', 'datetime_immutable', ['notnull' => false]);
        $fech->setPrimaryKey(['id']);
        $fech->addIndex(['data_inicio', 'data_fim'], 'idx_agenda_fechamentos_periodo');
        $fech->addForeignKeyConstraint('unidades', ['unidade_id'], ['id']);
        $fech->addForeignKeyConstraint('servicos', ['servico_id'], ['id']);
        $fech->addForeignKeyConstraint('agenda_turnos', ['turno_id'], ['id']);
        $fech->addForeignKeyConstraint('usuarios', ['usuario_criacao_id'], ['id']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('agenda_fechamentos');
        $schema->dropTable('agenda_turnos');
    }
}
