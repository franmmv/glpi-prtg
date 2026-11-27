<?php

namespace GlpiPlugin\Prtg;

use DbUtils;
use ITILCategory;
use Throwable;

/** Builds the PRTG object tree (probes, groups, devices and sensors) shown in GLPI. */
final class Tree
{
    private const CACHE_KEY = 'plugin_prtg_tree_raw';
    private const KIND_ORDER = ['down', 'partial', 'warning', 'unusual', 'ack', 'unknown', 'up', 'paused'];

    /** @return array{generated_at: string, nodes: array<int, array>, root: int, totals: array} */
    public static function load(bool $force = false): array
    {
        $raw = self::raw($force);
        $nodes = self::build($raw);
        self::attachCategories($nodes);
        self::attachTickets($nodes);
        return [
            'generated_at' => $raw['generated_at'],
            'nodes' => $nodes,
            'root' => 0,
            'totals' => $nodes[0]['counts'] ?? self::emptyCounts(),
        ];
    }

    /** Fetches raw PRTG tables, with a short shared cache to protect PRTG from concurrent refreshes. */
    public static function raw(bool $force = false, ?Client $client = null): array
    {
        global $GLPI_CACHE;
        if (!$force && $client === null) {
            try {
                $cached = $GLPI_CACHE->get(self::CACHE_KEY);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (Throwable) {
                // The cache is optional.
            }
        }
        $client ??= Settings::client();
        $raw = [
            'generated_at' => date('c'),
            'groups' => $client->table('groups', ['objid', 'group', 'parentid', 'probe', 'position', 'status']),
            'devices' => $client->table('devices', [
                'objid', 'device', 'parentid', 'probe', 'group', 'host', 'status', 'message', 'location', 'tags',
                'priority', 'position', 'comments',
            ]),
            'sensors' => $client->table('sensors', [
                'objid', 'sensor', 'parentid', 'status', 'message', 'lastvalue', 'priority', 'type', 'downtimesince',
                'lastcheck', 'interval', 'position',
            ]),
        ];
        try {
            $ttl = max(10, min(30, intdiv((int) Settings::get()['refresh_seconds'], 2)));
            $GLPI_CACHE->set(self::CACHE_KEY, $raw, $ttl);
        } catch (Throwable) {
            // The cache is optional.
        }
        return $raw;
    }

    public static function clearCache(): void
    {
        global $GLPI_CACHE;
        try {
            $GLPI_CACHE->delete(self::CACHE_KEY);
        } catch (Throwable) {
            // The cache is optional.
        }
    }

    public static function build(array $raw): array
    {
        $nodes = [];
        foreach ($raw['groups'] as $group) {
            $id = (int) $group['objid'];
            $nodes[$id] = self::node($id, $id === 0 ? 'root' : 'group', (string) ($group['group_raw'] ?? $group['group']),
                $id === 0 ? null : (int) $group['parentid'], (int) ($group['position_raw'] ?? 0));
        }
        if (!isset($nodes[0])) {
            $nodes[0] = self::node(0, 'root', 'Root', null, 0);
        }
        foreach ($raw['devices'] as $device) {
            $id = (int) $device['objid'];
            $nodes[$id] = self::node($id, 'device', (string) ($device['device_raw'] ?? $device['device']),
                (int) $device['parentid'], (int) ($device['position_raw'] ?? 0)) + [
                'host' => (string) ($device['host_raw'] ?? ''),
                'probe' => (string) ($device['probe_raw'] ?? ''),
                'message' => self::text($device['message_raw'] ?? ''),
                'location' => self::text($device['location_raw'] ?? ''),
                'tags' => trim((string) ($device['tags_raw'] ?? '')),
                'comments' => self::text($device['comments_raw'] ?? ''),
                'priority' => (int) ($device['priority_raw'] ?? 3),
                'device_status' => (int) ($device['status_raw'] ?? 0),
                'sensors' => [],
            ];
        }

        // Probes are not returned by the groups table: create them from their children.
        $probe_names = [];
        foreach (array_merge($raw['groups'], $raw['devices']) as $child) {
            $parent = (int) ($child['parentid'] ?? 0);
            if ($parent > 0 && !isset($nodes[$parent])) {
                $probe_names[$parent] ??= (string) ($child['probe_raw'] ?? '') ?: ('Sonda ' . $parent);
            }
        }
        foreach ($probe_names as $id => $name) {
            $nodes[$id] = self::node($id, 'probe', $name, 0, 0);
        }

        foreach ($raw['sensors'] as $sensor) {
            $device = (int) $sensor['parentid'];
            if (!isset($nodes[$device]) || $nodes[$device]['kind'] !== 'device') {
                continue;
            }
            $status = (int) ($sensor['status_raw'] ?? 1);
            $kind = Client::STATUS[$status]['kind'] ?? 'unknown';
            $nodes[$device]['sensors'][] = [
                'id' => (int) $sensor['objid'],
                'name' => (string) ($sensor['sensor_raw'] ?? $sensor['sensor']),
                'status' => $status,
                'kind' => $kind,
                'label' => Client::STATUS[$status]['label'] ?? (string) ($sensor['status'] ?? ''),
                'message' => self::text($sensor['message_raw'] ?? ''),
                'lastvalue' => self::text($sensor['lastvalue'] ?? ''),
                'priority' => (int) ($sensor['priority_raw'] ?? 3),
                'type' => self::text($sensor['type'] ?? ''),
                'downtime' => self::text($sensor['downtimesince'] ?? ''),
                'lastcheck' => self::text($sensor['lastcheck'] ?? ''),
                'interval' => self::text($sensor['interval'] ?? ''),
                'position' => (int) ($sensor['position_raw'] ?? 0),
            ];
            $nodes[$device]['counts'][$kind]++;
            $nodes[$device]['counts']['total']++;
        }

        foreach ($nodes as $id => $node) {
            $parent = $node['parent'];
            if ($parent === null || $id === 0) {
                continue;
            }
            if (!isset($nodes[$parent])) {
                $nodes[$id]['parent'] = $parent = 0;
            }
            $nodes[$parent]['children'][] = $id;
        }
        foreach ($nodes as $id => $node) {
            usort($nodes[$id]['children'], static fn($a, $b) => self::compare($nodes[$a], $nodes[$b]));
            if ($node['kind'] === 'device') {
                usort($nodes[$id]['sensors'], static fn($a, $b) => self::compare($a, $b));
            }
        }

        self::aggregate($nodes, 0, []);
        foreach ($nodes as $id => $node) {
            $nodes[$id]['status'] = self::worst($node['counts']);
            unset($nodes[$id]['position']);
        }
        return $nodes;
    }

    /** Returns the path of ancestors (root first) for a node. */
    public static function path(array $nodes, int $id): array
    {
        $path = [];
        $current = $nodes[$id]['parent'] ?? null;
        while ($current !== null && isset($nodes[$current]) && count($path) < 50) {
            array_unshift($path, $nodes[$current]['name']);
            $current = $nodes[$current]['parent'];
        }
        return $path;
    }

    /** @return array<int, string> */
    public static function categories(): array
    {
        global $DB;
        $entity = (int) Settings::get()['entities_id'];
        $criteria = (new DbUtils())->getEntitiesRestrictCriteria(ITILCategory::getTable(), '', $entity, true);
        $categories = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'completename'],
            'FROM' => ITILCategory::getTable(),
            'WHERE' => ['is_incident' => 1] + $criteria,
            'ORDER' => 'completename',
        ]) as $row) {
            $categories[(int) $row['id']] = (string) $row['completename'];
        }
        return $categories;
    }

    /** Resolves the category configured for a node or inherited from its ancestors. */
    public static function categoryFor(array $nodes, int $id): int
    {
        $current = $id;
        $depth = 0;
        while ($current !== null && isset($nodes[$current]) && $depth++ < 50) {
            if (!empty($nodes[$current]['category'])) {
                return (int) $nodes[$current]['category'];
            }
            $current = $nodes[$current]['parent'];
        }
        return (int) Settings::get()['itilcategories_id'];
    }

    public static function emptyCounts(): array
    {
        return array_fill_keys([...self::KIND_ORDER, 'total'], 0);
    }

    public static function worst(array $counts): string
    {
        foreach (self::KIND_ORDER as $kind) {
            if (($counts[$kind] ?? 0) > 0) {
                return $kind;
            }
        }
        return 'none';
    }

    private static function node(int $id, string $kind, string $name, ?int $parent, int $position): array
    {
        return [
            'id' => $id, 'kind' => $kind, 'name' => $name, 'parent' => $parent, 'position' => $position,
            'children' => [], 'counts' => self::emptyCounts(), 'category' => 0,
        ];
    }

    private static function aggregate(array &$nodes, int $id, array $seen): array
    {
        if (isset($seen[$id])) {
            return self::emptyCounts();
        }
        $seen[$id] = true;
        foreach ($nodes[$id]['children'] as $child) {
            foreach (self::aggregate($nodes, $child, $seen) as $kind => $count) {
                $nodes[$id]['counts'][$kind] += $count;
            }
        }
        return $nodes[$id]['counts'];
    }

    private static function compare(array $a, array $b): int
    {
        $kind_order = ['probe' => 0, 'group' => 1, 'device' => 1];
        return [($kind_order[$a['kind'] ?? ''] ?? 2), $a['position'] ?: PHP_INT_MAX, mb_strtolower($a['name'])]
            <=> [($kind_order[$b['kind'] ?? ''] ?? 2), $b['position'] ?: PHP_INT_MAX, mb_strtolower($b['name'])];
    }

    private static function text(mixed $value): string
    {
        return trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5));
    }

    public static function attachCategories(array &$nodes): void
    {
        global $DB;
        foreach ($DB->request(['SELECT' => ['prtg_id', 'itilcategories_id'], 'FROM' => Settings::NODES]) as $row) {
            if (isset($nodes[(int) $row['prtg_id']])) {
                $nodes[(int) $row['prtg_id']]['category'] = (int) $row['itilcategories_id'];
            }
        }
        foreach (array_keys($nodes) as $id) {
            $nodes[$id]['category_effective'] = self::categoryFor($nodes, $id);
        }
    }

    private static function attachTickets(array &$nodes): void
    {
        $devices = array_keys(array_filter($nodes, static fn($node) => $node['kind'] === 'device'));
        $open = Tickets::openForTree($devices);
        $by_node = [];
        foreach ($nodes as $id => $node) {
            $nodes[$id]['tickets'] = [];
            $nodes[$id]['open_tickets_count'] = 0;
            if ($node['kind'] === 'device') {
                foreach ($nodes[$id]['sensors'] as $i => $sensor) {
                    $nodes[$id]['sensors'][$i]['tickets'] = $open['sensors'][$sensor['id']] ?? [];
                }
            }
        }
        foreach ($open['devices'] as $device => $tickets) {
            $current = $device;
            $depth = 0;
            while ($current !== null && isset($nodes[$current]) && $depth++ < 50) {
                foreach ($tickets as $ticket) {
                    $by_node[$current][$ticket['id']] = $ticket;
                }
                $current = $nodes[$current]['parent'];
            }
        }
        foreach ($by_node as $id => $tickets) {
            krsort($tickets);
            $nodes[$id]['tickets'] = array_values($tickets);
            $nodes[$id]['open_tickets_count'] = count($tickets);
        }
    }
}
