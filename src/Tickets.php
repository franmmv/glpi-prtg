<?php

namespace GlpiPlugin\Prtg;

use CommonITILObject;
use CommonITILObject_CommonITILObject;
use ITILFollowup;
use RuntimeException;
use Session;
use Ticket;
use Ticket_Ticket;

/** Creates GLPI tickets from PRTG alerts and keeps the per-device ticket history. */
final class Tickets
{
    /** @return array<int, list<array{id: int, name: string, status: int, status_label: string, date: ?string}>> */
    public static function openByDevice(array $device_ids): array
    {
        return self::openForTree($device_ids)['devices'];
    }

    /**
     * Returns open GLPI tickets grouped both by PRTG device ID and by PRTG sensor ID.
     *
     * @return array{
     *   devices: array<int, list<array{id: int, name: string, status: int, status_label: string, date: ?string}>>,
     *   sensors: array<int, list<array{id: int, name: string, status: int, status_label: string, date: ?string}>>
     * }
     */
    public static function openForTree(array $device_ids): array
    {
        global $DB;
        if ($device_ids === []) {
            return ['devices' => [], 'sensors' => []];
        }
        self::reconcileMerged($device_ids);
        $devices = [];
        $sensors = [];
        $seen_device = [];
        $seen_sensor = [];
        foreach ($DB->request([
            'SELECT' => ['l.prtg_device_id', 'l.prtg_sensor_id', 't.id', 't.name', 't.status', 't.date'],
            'FROM' => Settings::LINKS . ' AS l',
            'INNER JOIN' => [Ticket::getTable() . ' AS t' => ['ON' => ['l' => 'tickets_id', 't' => 'id']]],
            'WHERE' => [
                'l.prtg_device_id' => array_values($device_ids),
                't.is_deleted' => 0,
                't.status' => Ticket::getNotSolvedStatusArray(),
            ],
            'ORDER' => 't.id DESC',
        ]) as $row) {
            $ticket = self::ticketRow($row);
            $ticket_id = $ticket['id'];
            $device = (int) $row['prtg_device_id'];
            if (!isset($seen_device[$device][$ticket_id])) {
                $seen_device[$device][$ticket_id] = true;
                $devices[$device][] = $ticket;
            }
            $sensor = (int) $row['prtg_sensor_id'];
            if ($sensor > 0 && !isset($seen_sensor[$sensor][$ticket_id])) {
                $seen_sensor[$sensor][$ticket_id] = true;
                $sensors[$sensor][] = $ticket;
            }
        }
        return ['devices' => $devices, 'sensors' => $sensors];
    }

    /** Full ticket history of a device, newest first, with the PRTG sensors linked to each ticket. */
    public static function history(int $device_id): array
    {
        global $DB;
        self::reconcileMerged([$device_id]);
        $tickets = [];
        foreach ($DB->request([
            'SELECT' => ['l.*', 't.name AS ticket_name', 't.status AS ticket_status', 't.date AS ticket_date', 't.is_deleted'],
            'FROM' => Settings::LINKS . ' AS l',
            'LEFT JOIN' => [Ticket::getTable() . ' AS t' => ['ON' => ['l' => 'tickets_id', 't' => 'id']]],
            'WHERE' => ['l.prtg_device_id' => $device_id],
            'ORDER' => ['l.tickets_id DESC', 'l.id ASC'],
        ]) as $row) {
            $id = (int) $row['tickets_id'];
            $tickets[$id] ??= [
                'id' => $id,
                'name' => $row['ticket_name'] ?? 'Incidencia eliminada',
                'status' => (int) ($row['ticket_status'] ?? 0),
                'status_label' => $row['ticket_status'] !== null ? Ticket::getStatus($row['ticket_status']) : 'Eliminada',
                'open' => $row['ticket_status'] !== null && !$row['is_deleted']
                    && in_array((int) $row['ticket_status'], Ticket::getNotSolvedStatusArray(), true),
                'date' => $row['ticket_date'],
                'events' => [],
            ];
            $tickets[$id]['events'][] = [
                'origin' => $row['origin'],
                'sensor' => $row['sensor_name'],
                'status' => Client::STATUS[(int) $row['prtg_status']]['label'] ?? '',
                'message' => $row['message'],
                'date' => $row['date_creation'],
            ];
        }
        return array_values($tickets);
    }

    /**
     * @param array $device Device node from Tree::build().
     * @param list<array> $sensors Sensors included in the ticket.
     */
    public static function create(array $device, array $path, array $sensors, array $options, string $origin): int
    {
        $settings = Settings::get();
        $urgency = (int) ($options['urgency'] ?? self::urgencyFor($sensors));
        $impact = (int) ($options['impact'] ?? $settings['impact']);
        $input = [
            'name' => mb_substr(trim((string) ($options['name'] ?? '')) ?: self::title($device, $sensors), 0, 250),
            'content' => self::content($device, $path, $sensors, (string) ($options['notes'] ?? '')),
            'entities_id' => (int) $settings['entities_id'],
            'type' => Ticket::INCIDENT_TYPE,
            'urgency' => min(5, max(1, $urgency)),
            'impact' => min(5, max(1, $impact)),
            'itilcategories_id' => (int) ($options['itilcategories_id'] ?? 0),
            'requesttypes_id' => 0,
        ];
        $input['priority'] = CommonITILObject::computePriority($input['urgency'], $input['impact']);
        if ($origin === 'manual') {
            $user_id = (int) (Session::getLoginUserID() ?: 0);
            if ($user_id > 0) {
                $input['_users_id_requester'] = $user_id;
                $input['users_id_recipient'] = $user_id;
            }
        } elseif (!empty($settings['users_id_requester'])) {
            $user_id = (int) $settings['users_id_requester'];
            $input['_users_id_requester'] = $user_id;
            $input['users_id_recipient'] = $user_id;
            $input['_auto_import'] = true;
        }
        if (!empty($settings['groups_id_assign'])) {
            $input['_groups_id_assign'] = (int) $settings['groups_id_assign'];
        }
        $ticket = new Ticket();
        $id = $ticket->add($input);
        if (!$id) {
            throw new RuntimeException('GLPI no pudo crear la incidencia. Revisa la entidad y la categoría configuradas.');
        }
        self::record((int) $id, $device, $sensors, $origin);
        return (int) $id;
    }

    public static function followup(int $ticket_id, array $device, array $path, array $sensors, string $notes, string $origin): void
    {
        $content = '<p><strong>Nueva alerta de PRTG asociada a este nodo.</strong></p>'
            . self::content($device, $path, $sensors, $notes);
        $followup_input = [
            'itemtype' => Ticket::class,
            'items_id' => $ticket_id,
            'content' => $content,
            'is_private' => 0,
            'requesttypes_id' => 0,
        ];
        if ($origin === 'auto') {
            $auto_user_id = (int) (Settings::get()['users_id_requester'] ?? 0);
            if ($auto_user_id > 0) {
                $followup_input['users_id'] = $auto_user_id;
            }
        }
        $followup = new ITILFollowup();
        if (!$followup->add($followup_input)) {
            throw new RuntimeException(sprintf('GLPI no pudo añadir el seguimiento a la incidencia #%d.', $ticket_id));
        }
        self::record($ticket_id, $device, $sensors, $origin);
    }

    public static function linkExisting(
        int $ticket_id,
        array $device,
        array $path,
        array $sensors,
        string $notes,
        bool $add_followup,
        string $origin,
    ): void {
        $ticket = new Ticket();
        if (!$ticket->getFromDB($ticket_id) || $ticket->fields['is_deleted'] || !$ticket->canViewItem()) {
            throw new RuntimeException(sprintf('No se encontró la incidencia #%d o no tienes acceso a ella.', $ticket_id));
        }
        if ($add_followup) {
            self::followup($ticket_id, $device, $path, $sensors, $notes, $origin);
            return;
        }
        self::record($ticket_id, $device, $sensors, $origin);
    }

    public static function reassign(int $from_ticket_id, int $to_ticket_id): int
    {
        global $DB;
        if ($from_ticket_id <= 0 || $to_ticket_id <= 0 || $from_ticket_id === $to_ticket_id) {
            return 0;
        }
        $DB->update(Settings::LINKS, ['tickets_id' => $to_ticket_id], ['tickets_id' => $from_ticket_id]);
        return $DB->affectedRows();
    }

    /** Reassigns any PRTG link pointing to a soft-deleted ticket that was merged into a live parent ticket. */
    public static function reconcileMerged(?array $device_ids = null): void
    {
        global $DB;
        $where = ['t.is_deleted' => 1];
        if ($device_ids !== null) {
            if ($device_ids === []) {
                return;
            }
            $where['l.prtg_device_id'] = array_values($device_ids);
        }
        $deleted_ids = [];
        foreach ($DB->request([
            'SELECT' => ['l.tickets_id'],
            'DISTINCT' => true,
            'FROM' => Settings::LINKS . ' AS l',
            'INNER JOIN' => [Ticket::getTable() . ' AS t' => ['ON' => ['l' => 'tickets_id', 't' => 'id']]],
            'WHERE' => $where,
        ]) as $row) {
            $deleted_ids[] = (int) $row['tickets_id'];
        }
        foreach ($deleted_ids as $deleted_id) {
            $target = self::resolveMergeTarget($deleted_id);
            if ($target !== null) {
                self::reassign($deleted_id, $target);
            }
        }
    }

    private static function resolveMergeTarget(int $ticket_id): ?int
    {
        global $DB;
        $current = $ticket_id;
        $visited = [$ticket_id => true];
        for ($hop = 0; $hop < 10; $hop++) {
            $next = 0;
            $fup = $DB->request([
                'SELECT' => ['items_id'],
                'FROM' => ITILFollowup::getTable(),
                'WHERE' => ['itemtype' => Ticket::class, 'sourceitems_id' => $current],
                'ORDER' => 'id DESC',
                'LIMIT' => 1,
            ])->current();
            if (is_array($fup) && !empty($fup['items_id'])) {
                $next = (int) $fup['items_id'];
            } else {
                $link = $DB->request([
                    'SELECT' => ['tickets_id_2'],
                    'FROM' => Ticket_Ticket::getTable(),
                    'WHERE' => [
                        'tickets_id_1' => $current,
                        'link' => [
                            CommonITILObject_CommonITILObject::SON_OF,
                            CommonITILObject_CommonITILObject::DUPLICATE_WITH,
                        ],
                    ],
                    'ORDER' => 'id DESC',
                    'LIMIT' => 1,
                ])->current();
                if (is_array($link) && !empty($link['tickets_id_2'])) {
                    $next = (int) $link['tickets_id_2'];
                }
            }
            if ($next <= 0 || isset($visited[$next])) {
                return null;
            }
            $visited[$next] = true;
            $target = new Ticket();
            if (!$target->getFromDB($next)) {
                return null;
            }
            if (!$target->fields['is_deleted']) {
                return $next;
            }
            $current = $next;
        }
        return null;
    }

    public static function isOpen(int $ticket_id): bool
    {
        $ticket = new Ticket();
        return $ticket->getFromDB($ticket_id) && !$ticket->fields['is_deleted']
            && in_array((int) $ticket->fields['status'], Ticket::getNotSolvedStatusArray(), true);
    }

    public static function urgencyFor(array $sensors): int
    {
        $rules = Settings::get()['rules'];
        $urgency = 0;
        foreach ($sensors as $sensor) {
            $kind = Settings::alertKind((int) $sensor['status']);
            if ($kind !== null) {
                $urgency = max($urgency, (int) $rules[$kind]['urgency']);
            }
        }
        return $urgency ?: 3;
    }

    public static function title(array $device, array $sensors): string
    {
        if (count($sensors) === 1) {
            return sprintf('[PRTG] %s: %s (%s)', $device['name'], $sensors[0]['name'], $sensors[0]['label']);
        }
        if ($sensors === []) {
            return sprintf('[PRTG] %s', $device['name']);
        }
        return sprintf('[PRTG] %s: %d alertas', $device['name'], count($sensors));
    }

    private static function content(array $device, array $path, array $sensors, string $notes): string
    {
        $e = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $client = Settings::client();

        $summary_parts = [];
        $count_labels = [
            'down' => 'Fallo',
            'partial' => 'Fallo parcial',
            'warning' => 'Advertencia',
            'unusual' => 'Inusual',
            'ack' => 'Confirmado',
            'paused' => 'Pausado',
            'unknown' => 'Desconocido',
            'up' => 'OK',
        ];
        foreach ($count_labels as $kind => $label) {
            $n = (int) ($device['counts'][$kind] ?? 0);
            if ($n > 0) {
                $summary_parts[] = $n . ' ' . $label;
            }
        }

        $header_lines = [
            '<strong>Dispositivo:</strong> ' . $e($device['name'])
                . ($device['host'] !== '' ? ' (<code>' . $e($device['host']) . '</code>)' : ''),
            '<strong>Ubicación en PRTG:</strong> ' . $e(implode(' › ', $path)),
        ];
        if ($summary_parts !== []) {
            $header_lines[] = '<strong>Resumen de sensores:</strong> ' . $e(implode(' · ', $summary_parts));
        }
        if ($device['message'] !== '' && $device['message'] !== 'OK') {
            $header_lines[] = '<strong>Mensaje del dispositivo:</strong> ' . $e($device['message']);
        }
        $header_lines[] = '<strong>Detectado:</strong> ' . $e(date('d/m/Y H:i'));
        $header_lines[] = '<strong>Enlace PRTG:</strong> <a href="' . $e($client->objectUrl('device', $device['id'])) . '">Abrir el dispositivo en PRTG</a>';

        $html = '<p>' . implode('<br>', $header_lines) . '</p>';

        if ($sensors !== []) {
            $html .= '<hr><p><strong>Sensores incluidos (' . count($sensors) . ')</strong></p>';
            foreach ($sensors as $sensor) {
                $meta = [];
                if (($sensor['type'] ?? '') !== '') {
                    $meta[] = 'Tipo: ' . $e($sensor['type']);
                }
                if (($sensor['lastvalue'] ?? '') !== '') {
                    $meta[] = 'Último valor: <code>' . $e($sensor['lastvalue']) . '</code>';
                }
                if (($sensor['downtime'] ?? '') !== '') {
                    $meta[] = 'Caído desde: ' . $e($sensor['downtime']);
                }
                $html .= '<p><strong><a href="' . $e($client->objectUrl('sensor', $sensor['id'])) . '">'
                    . $e($sensor['name']) . '</a></strong> — <strong>' . $e($sensor['label']) . '</strong>';
                if ($meta !== []) {
                    $html .= '<br>' . implode(' · ', $meta);
                }
                $html .= '</p>';
                $message = trim((string) ($sensor['message'] ?? ''));
                if ($message !== '' && $message !== 'OK') {
                    $html .= '<blockquote>' . nl2br($e($message)) . '</blockquote>';
                }
            }
        }

        if (trim($notes) !== '') {
            $html .= '<hr><p><strong>Notas</strong></p><p>' . nl2br($e(trim($notes))) . '</p>';
        }

        return $html;
    }

    private static function record(int $ticket_id, array $device, array $sensors, string $origin): void
    {
        global $DB;
        $user = $origin === 'auto'
            ? (int) (Settings::get()['users_id_requester'] ?? 0)
            : (int) (Session::getLoginUserID() ?: 0);
        foreach ($sensors ?: [null] as $sensor) {
            $DB->insert(Settings::LINKS, [
                'tickets_id' => $ticket_id,
                'prtg_device_id' => $device['id'],
                'prtg_sensor_id' => $sensor['id'] ?? 0,
                'device_name' => mb_substr($device['name'], 0, 255),
                'sensor_name' => mb_substr($sensor['name'] ?? '', 0, 255),
                'prtg_status' => $sensor['status'] ?? $device['device_status'],
                'message' => $sensor['message'] ?? $device['message'],
                'origin' => $origin,
                'users_id' => $user,
                'date_creation' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    private static function ticketRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'status' => (int) $row['status'],
            'status_label' => Ticket::getStatus($row['status']),
            'date' => $row['date'],
        ];
    }
}
