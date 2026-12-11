<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 4: WhatsApp notifications log (idempotent D-3/D-2/D-1) and conversational state sessions.
 */
final class Version20261211200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create agenda_whatsapp_notificacoes and agenda_whatsapp_sessoes tables';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('agenda_whatsapp_notificacoes')) {
            $t = $schema->createTable('agenda_whatsapp_notificacoes');
            $t->addColumn('id', 'integer', ['autoincrement' => true]);
            $t->addColumn('agendamento_id', 'integer');
            $t->addColumn('tipo', 'string', ['length' => 30]);
            $t->addColumn('telefone', 'string', ['length' => 25]);
            $t->addColumn('mensagem', 'text');
            $t->addColumn('status', 'string', ['length' => 20, 'default' => 'ENFILEIRADO']);
            $t->addColumn('tentativas', 'smallint', ['default' => 0]);
            $t->addColumn('erro', 'string', ['length' => 255, 'notnull' => false]);
            $t->addColumn('enviado_em', 'datetime_immutable', ['notnull' => false]);
            $t->addColumn('created_at', 'datetime_immutable');
            $t->addColumn('updated_at', 'datetime_immutable', ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['agendamento_id', 'tipo'], 'uniq_whatsapp_notif_agendamento_tipo');
            $t->addIndex(['status', 'created_at'], 'idx_whatsapp_notif_status');
            $t->addForeignKeyConstraint(
                'agendamentos',
                ['agendamento_id'],
                ['id'],
                ['onDelete' => 'CASCADE'],
                'fk_whatsapp_notif_agendamento',
            );
        }

        if (!$schema->hasTable('agenda_whatsapp_sessoes')) {
            $s = $schema->createTable('agenda_whatsapp_sessoes');
            $s->addColumn('id', 'integer', ['autoincrement' => true]);
            $s->addColumn('telefone', 'string', ['length' => 25]);
            $s->addColumn('agendamento_id', 'integer', ['notnull' => false]);
            $s->addColumn('estado', 'string', ['length' => 30, 'default' => 'AGUARDANDO_ACAO']);
            $s->addColumn('contexto_json', 'json');
            $s->addColumn('expira_em', 'datetime_immutable');
            $s->addColumn('created_at', 'datetime_immutable');
            $s->addColumn('updated_at', 'datetime_immutable', ['notnull' => false]);
            $s->setPrimaryKey(['id']);
            $s->addUniqueIndex(['telefone'], 'uniq_whatsapp_sessao_telefone');
            $s->addForeignKeyConstraint(
                'agendamentos',
                ['agendamento_id'],
                ['id'],
                ['onDelete' => 'SET NULL'],
                'fk_whatsapp_sessao_agendamento',
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('agenda_whatsapp_sessoes')) {
            $schema->dropTable('agenda_whatsapp_sessoes');
        }
        if ($schema->hasTable('agenda_whatsapp_notificacoes')) {
            $schema->dropTable('agenda_whatsapp_notificacoes');
        }
    }
}
