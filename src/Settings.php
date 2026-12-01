<?php

namespace GlpiPlugin\Prtg;

use Config;
use CronTask;
use GLPIKey;
use Session;
use Ticket;

final class Settings
{
    public const CONTEXT = 'plugin:prtg';
    public const NODES = 'glpi_plugin_prtg_nodes';
    public const LINKS = 'glpi_plugin_prtg_tickets';
    public const ALARMS = 'glpi_plugin_prtg_alarms';

    /** PRTG status categories that can trigger automatic tickets. */
    public const ALERT_KINDS = [
        'down' => ['label' => 'Fallo', 'statuses' => [5]],
        'partial' => ['label' => 'Fallo parcial', 'statuses' => [14]],
        'ack' => ['label' => 'Fallo confirmado', 'statuses' => [13]],
        'warning' => ['label' => 'Advertencia', 'statuses' => [4]],
        'unusual' => ['label' => 'Inusual', 'statuses' => [10]],
    ];

    public const DEFAULTS = [
        'url' => '',
        'verify_ssl' => false,
        'timeout' => 15,
        'refresh_seconds' => 60,
        'entities_id' => 0,
        'itilcategories_id' => 0,
        'groups_id_assign' => 0,
        'users_id_requester' => 0,
        'impact' => 3,
        'auto_enabled' => false,
        'cron_minutes' => 5,
        'min_priority' => 1,
        'auto_followup' => true,
        'auto_ack' => false,
        'rules' => [
            'down' => ['auto' => true, 'urgency' => 4],
            'partial' => ['auto' => true, 'urgency' => 3],
            'ack' => ['auto' => false, 'urgency' => 3],
            'warning' => ['auto' => false, 'urgency' => 3],
            'unusual' => ['auto' => false, 'urgency' => 2],
        ],
    ];

    public const ACK_DURATIONS = [
        60 => '1 hora', 120 => '2 horas', 240 => '4 horas', 480 => '8 horas', 720 => '12 horas',
        1440 => '24 horas', 2880 => '48 horas', 10080 => '1 semana', 0 => 'Indefinido',
    ];

    private static ?array $cache = null;

    public static function get(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $values = Config::getConfigurationValues(self::CONTEXT, ['settings']);
        $stored = json_decode($values['settings'] ?? '', true);
        $settings = array_replace(self::DEFAULTS, is_array($stored) ? $stored : []);
        $settings['users_id_requester'] = max(0, (int) ($settings['users_id_requester'] ?? 0));
        $rules = is_array($settings['rules']) ? $settings['rules'] : [];
        foreach (self::DEFAULTS['rules'] as $kind => $default) {
            $rule = is_array($rules[$kind] ?? null) ? $rules[$kind] : [];
            $settings['rules'][$kind] = [
                'auto' => (bool) ($rule['auto'] ?? $default['auto']),
                'urgency' => min(5, max(1, (int) ($rule['urgency'] ?? $default['urgency']))),
            ];
        }
        return self::$cache = $settings;
    }

    public static function save(array $settings): void
    {
        Config::setConfigurationValues(self::CONTEXT, ['settings' => json_encode($settings, JSON_THROW_ON_ERROR)]);
        self::$cache = null;

        $task = new CronTask();
        if ($task->getFromDBbyName(AlarmSync::class, AlarmSync::TASK)) {
            $task->update([
                'id' => $task->getID(),
                'frequency' => $settings['cron_minutes'] * MINUTE_TIMESTAMP,
                'state' => $settings['auto_enabled'] ? CronTask::STATE_WAITING : CronTask::STATE_DISABLE,
            ]);
        }
    }

    public static function apiKey(): string
    {
        $values = Config::getConfigurationValues(self::CONTEXT, ['api_key']);
        $value = (string) ($values['api_key'] ?? '');
        return $value === '' ? '' : (string) (new GLPIKey())->decrypt($value);
    }

    public static function saveApiKey(string $key): void
    {
        // The secured_configs hook makes GLPI encrypt this value.
        Config::setConfigurationValues(self::CONTEXT, ['api_key' => $key]);
    }

    public static function client(?array $override = null): Client
    {
        $settings = self::get();
        return new Client(
            (string) ($override['url'] ?? $settings['url']),
            (string) ($override['api_key'] ?? self::apiKey()),
            (bool) ($override['verify_ssl'] ?? $settings['verify_ssl']),
            (int) ($override['timeout'] ?? $settings['timeout']),
        );
    }

    /** Maps a PRTG status code to the alert kind used by the rules. */
    public static function alertKind(int $status): ?string
    {
        foreach (self::ALERT_KINDS as $kind => $definition) {
            if (in_array($status, $definition['statuses'], true)) {
                return $kind;
            }
        }
        return null;
    }

    public static function canView(): bool
    {
        return Session::getCurrentInterface() === 'central'
            && (Session::haveRight('config', READ)
                || Session::haveRightsOr('ticket', [Ticket::READALL, Ticket::READGROUP, Ticket::READASSIGN]));
    }

    public static function canCreateTicket(): bool
    {
        return Session::haveRight('ticket', CREATE);
    }

    public static function canAcknowledge(): bool
    {
        return Session::haveRight('config', UPDATE) || Session::haveRight('ticket', UPDATE);
    }

    public static function canCategorize(): bool
    {
        return Session::haveRight('config', UPDATE) || Session::haveRight('itilcategory', UPDATE);
    }
}
