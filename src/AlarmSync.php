<?php

namespace GlpiPlugin\Prtg;

use CommonGLPI;
use CronTask;
use Throwable;
use Toolbox;

/** Scheduled task that opens GLPI tickets for new or reactivated PRTG alerts. */
final class AlarmSync extends CommonGLPI
{
    public const TASK = 'prtgalarms';

    public static function getTypeName($nb = 0)
    {
        return 'Alertas de PRTG';
    }

    public static function cronInfo($name)
    {
        return $name === self::TASK ? ['description' => 'Abrir incidencias a partir de las alertas de PRTG'] : [];
    }

    public static function cronPrtgalarms(CronTask $task): int
    {
        try {
            $result = self::run();
        } catch (Throwable $e) {
            $task->log('Error: ' . $e->getMessage());
            Toolbox::logInFile('prtg', 'Sincronización de alertas: ' . $e->getMessage() . "\n");
            return -1;
        }
        $task->addVolume($result['created'] + $result['followups']);
        $task->log(sprintf(
            '%d alertas activas, %d nuevas o reactivadas, %d incidencias creadas, %d seguimientos.',
            $result['active'], $result['events'], $result['created'], $result['followups'],
        ));
        foreach ($result['errors'] as $error) {
            $task->log('Error: ' . $error);
        }
        return $result['created'] + $result['followups'] > 0 ? 1 : 0;
    }

    /** @return array{active: int, events: int, created: int, followups: int, errors: list<string>} */
    public static function run(): array
    {
        global $DB;
        $settings = Settings::get();
        $result = ['active' => 0, 'events' => 0, 'created' => 0, 'followups' => 0, 'errors' => []];
        if (!$settings['auto_enabled']) {
            return $result;
        }

        $nodes = Tree::build(Tree::raw(true));
        Tree::attachCategories($nodes);

        $active = [];
        foreach ($nodes as $node) {
            if ($node['kind'] !== 'device') {
                continue;
            }
            foreach ($node['sensors'] as $sensor) {
                $kind = Settings::alertKind($sensor['status']);
                if ($kind !== null && $settings['rules'][$kind]['auto'] && $sensor['priority'] >= $settings['min_priority']) {
                    $active[$sensor['id']] = ['device' => $node['id'], 'sensor' => $sensor, 'kind' => $kind];
                }
            }
        }
        $result['active'] = count($active);

        $known = [];
        foreach ($DB->request(['FROM' => Settings::ALARMS]) as $row) {
            $known[(int) $row['prtg_sensor_id']] = $row;
        }

        $events = [];
        $now = date('Y-m-d H:i:s');
        foreach ($active as $sensor_id => $alarm) {
            $previous = $known[$sensor_id] ?? null;
            if ($previous === null || Settings::alertKind((int) $previous['prtg_status']) !== $alarm['kind']) {
                $events[$alarm['device']][] = $alarm['sensor'];
            }
            $DB->updateOrInsert(Settings::ALARMS, [
                'prtg_device_id' => $alarm['device'],
                'prtg_status' => $alarm['sensor']['status'],
                'date_first' => $previous['date_first'] ?? $now,
                'date_last' => $now,
            ], ['prtg_sensor_id' => $sensor_id]);
        }
        foreach (array_diff_key($known, $active) as $sensor_id => $row) {
            $DB->delete(Settings::ALARMS, ['prtg_sensor_id' => $sensor_id]);
        }

        if ($events === []) {
            return $result;
        }
        $result['events'] = array_sum(array_map('count', $events));
        $open = Tickets::openByDevice(array_keys($events));
        $client = Settings::client();
        foreach ($events as $device_id => $sensors) {
            $device = $nodes[$device_id];
            $path = Tree::path($nodes, $device_id);
            try {
                if (isset($open[$device_id][0])) {
                    if ($settings['auto_followup']) {
                        Tickets::followup($open[$device_id][0]['id'], $device, $path, $sensors, '', 'auto');
                        $result['followups']++;
                    }
                    continue;
                }
                $ticket_id = Tickets::create($device, $path, $sensors, [
                    'itilcategories_id' => $device['category_effective'],
                ], 'auto');
                $result['created']++;
                if ($settings['auto_ack']) {
                    foreach ($sensors as $sensor) {
                        if (in_array($sensor['status'], Client::ACKNOWLEDGEABLE, true)) {
                            $client->acknowledge($sensor['id'], sprintf('Incidencia GLPI #%d', $ticket_id), 0);
                        }
                    }
                }
            } catch (Throwable $e) {
                $result['errors'][] = $device['name'] . ': ' . $e->getMessage();
            }
        }
        Tree::clearCache();
        return $result;
    }
}
