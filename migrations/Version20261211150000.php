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
 * Creates agendamento_detalhes, agenda_excecoes_diarias, and agenda_lista_espera (Phase 3).
 */
final class Version20261211150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Creates agendamento_detalhes, agenda_excecoes_diarias, and agenda_lista_espera tables';
    }

    public function up(Schema $schema): void
    {
        $det = $schema->createTable('agendamento_detalhes');
        $det->addColumn('id', 'integer', ['autoincrement' => true]);
        $det->addColumn('agendamento_id', 'integer');
        $det->addColumn('turno_id', 'integer', ['notnull' => false]);
        $det->addColumn('prioridade_id', 'integer', ['notnull' => false]);
        $det->addColumn('usuario_criacao_id', 'integer', ['notnull' => false]);
        $det->addColumn('atendimento_id', 'integer', ['notnull' => false]);
        $det->addColumn('bloco_hora', 'time');
        $det->addColumn('tipo_origem', 'string', ['length' => 30]);
        $det->addColumn('canal_origem', 'string', ['length' => 30]);
        $det->addColumn('status_confirmacao', 'string', ['length' => 30]);
        $det->addColumn('observacao', 'string', ['length' => 255, 'notnull' => false]);
        $det->addColumn('created_at', 'datetime_immutable');
        $det->addColumn('updated_at', 'datetime_immutable', ['notnull' => false]);
        $det->setPrimaryKey(['id']);
        $det->addUniqueIndex(['agendamento_id'], 'uniq_agendamento_detalhes_agendamento');
        $det->addForeignKeyConstraint('agendamentos', ['agendamento_id'], ['id'], ['onDelete' => 'CASCADE']);
        $det->addForeignKeyConstraint('agenda_turnos', ['turno_id'], ['id']);
        $det->addForeignKeyConstraint('prioridades', ['prioridade_id'], ['id']);
        $det->addForeignKeyConstraint('usuarios', ['usuario_criacao_id'], ['id']);

        $exc = $schema->createTable('agenda_excecoes_diarias');
        $exc->addColumn('id', 'integer', ['autoincrement' => true]);
        $exc->addColumn('unidade_id', 'integer');
        $exc->addColumn('servico_id', 'integer');
        $exc->addColumn('turno_id', 'integer');
        $exc->addColumn('usuario_id', 'integer', ['notnull' => false]);
        $exc->addColumn('data', 'date');
        $exc->addColumn('total_vagas_ajustado', 'integer');
        $exc->addColumn('motivo', 'string', ['length' => 255, 'notnull' => false]);
        $exc->addColumn('created_at', 'datetime_immutable');
        $exc->addColumn('updated_at', 'datetime_immutable', ['notnull' => false]);
        $exc->setPrimaryKey(['id']);
        $exc->addUniqueIndex(['turno_id', 'data'], 'uniq_agenda_excecao_turno_data');
        $exc->addForeignKeyConstraint('unidades', ['unidade_id'], ['id']);
        $exc->addForeignKeyConstraint('servicos', ['servico_id'], ['id']);
        $exc->addForeignKeyConstraint('agenda_turnos', ['turno_id'], ['id']);
        $exc->addForeignKeyConstraint('usuarios', ['usuario_id'], ['id']);

        $esp = $schema->createTable('agenda_lista_espera');
        $esp->addColumn('id', 'integer', ['autoincrement' => true]);
        $esp->addColumn('unidade_id', 'integer');
        $esp->addColumn('servico_id', 'integer');
        $esp->addColumn('cliente_id', 'integer');
        $esp->addColumn('prioridade_id', 'integer', ['notnull' => false]);
        $esp->addColumn('data', 'date');
        $esp->addColumn('faixa_horaria', 'string', ['length' => 40, 'notnull' => false]);
        $esp->addColumn('status', 'string', ['length' => 30]);
        $esp->addColumn('observacao', 'string', ['length' => 255, 'notnull' => false]);
        $esp->addColumn('created_at', 'datetime_immutable');
        $esp->addColumn('updated_at', 'datetime_immutable', ['notnull' => false]);
        $esp->setPrimaryKey(['id']);
        $esp->addIndex(['unidade_id', 'servico_id', 'data'], 'idx_agenda_lista_espera_data');
        $esp->addForeignKeyConstraint('unidades', ['unidade_id'], ['id']);
        $esp->addForeignKeyConstraint('servicos', ['servico_id'], ['id']);
        $esp->addForeignKeyConstraint('clientes', ['cliente_id'], ['id']);
        $esp->addForeignKeyConstraint('prioridades', ['prioridade_id'], ['id']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('agenda_lista_espera');
        $schema->dropTable('agenda_excecoes_diarias');
        $schema->dropTable('agendamento_detalhes');
    }
}
