<?php

use GlpiPlugin\Prtg\AlarmSync;
use GlpiPlugin\Prtg\Settings;
use GlpiPlugin\Prtg\Tickets;

function plugin_prtg_install(): bool
{
    global $DB;

    $tables = [
        Settings::NODES => <<<'SQL'
            CREATE TABLE %s (
              `id` int unsigned NOT NULL AUTO_INCREMENT,
              `prtg_id` int NOT NULL,
              `kind` varchar(10) NOT NULL,
              `name` varchar(255) NOT NULL DEFAULT '',
              `itilcategories_id` int unsigned NOT NULL DEFAULT 0,
              `date_mod` timestamp NULL DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `prtg_id` (`prtg_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        Settings::LINKS => <<<'SQL'
            CREATE TABLE %s (
              `id` int unsigned NOT NULL AUTO_INCREMENT,
              `tickets_id` int unsigned NOT NULL,
              `prtg_device_id` int NOT NULL,
              `prtg_sensor_id` int NOT NULL DEFAULT 0,
              `device_name` varchar(255) NOT NULL DEFAULT '',
              `sensor_name` varchar(255) NOT NULL DEFAULT '',
              `prtg_status` int NOT NULL DEFAULT 0,
              `message` text,
              `origin` varchar(10) NOT NULL,
              `users_id` int unsigned NOT NULL DEFAULT 0,
              `date_creation` timestamp NULL DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `prtg_device_id` (`prtg_device_id`),
              KEY `tickets_id` (`tickets_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        Settings::ALARMS => <<<'SQL'
            CREATE TABLE %s (
              `prtg_sensor_id` int NOT NULL,
              `prtg_device_id` int NOT NULL,
              `prtg_status` int NOT NULL,
              `date_first` timestamp NULL DEFAULT NULL,
              `date_last` timestamp NULL DEFAULT NULL,
              PRIMARY KEY (`prtg_sensor_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
    ];
    foreach ($tables as $table => $sql) {
        if (!$DB->tableExists($table)) {
            $DB->doQuery(sprintf($sql, $DB::quoteName($table)));
        }
    }

    $current = Config::getConfigurationValues(Settings::CONTEXT, ['settings']);
    if (empty($current['settings'])) {
        Config::setConfigurationValues(Settings::CONTEXT, ['settings' => json_encode(Settings::DEFAULTS)]);
    }

    CronTask::register(AlarmSync::class, AlarmSync::TASK, Settings::get()['cron_minutes'] * MINUTE_TIMESTAMP, [
        'state' => Settings::get()['auto_enabled'] ? CronTask::STATE_WAITING : CronTask::STATE_DISABLE,
        'comment' => 'Abre incidencias a partir de las alertas activas de PRTG.',
    ]);

    foreach (array_keys($tables) as $table) {
        if (!$DB->tableExists($table)) {
            return false;
        }
    }
    return true;
}

function plugin_prtg_uninstall(): bool
{
    global $DB;
    foreach ([Settings::NODES, Settings::LINKS, Settings::ALARMS] as $table) {
        $DB->dropTable($table, true);
    }
    Config::deleteConfigurationValues(Settings::CONTEXT, ['settings', 'api_key']);
    CronTask::unregister('prtg');
    return true;
}

function plugin_prtg_ticket_purged(Ticket $ticket): void
{
    global $DB;
    $DB->delete(Settings::LINKS, ['tickets_id' => $ticket->getID()]);
}

/** Follows ticket merges: when GLPI copies a ticket into a parent followup, move PRTG links to the parent. */
function plugin_prtg_followup_added(ITILFollowup $followup): void
{
    if (($followup->fields['itemtype'] ?? '') !== Ticket::class) {
        return;
    }
    $source = (int) ($followup->fields['sourceitems_id'] ?? 0);
    $target = (int) ($followup->fields['items_id'] ?? 0);
    if ($source > 0 && $target > 0 && $source !== $target) {
        Tickets::reassign($source, $target);
    }
}
