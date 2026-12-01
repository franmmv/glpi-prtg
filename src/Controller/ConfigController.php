<?php

namespace GlpiPlugin\Prtg\Controller;

use Config;
use CronTask;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use Glpi\DependencyInjection\PublicService;
use GlpiPlugin\Prtg\AlarmSync;
use GlpiPlugin\Prtg\Settings;
use GlpiPlugin\Prtg\Tree;
use Group;
use Html;
use ITILCategory;
use JsonException;
use Session;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;
use User;

final class ConfigController implements PublicService
{
    #[Route('/config', name: 'config', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        Session::checkCentralAccess();
        Session::checkRight('config', $request->isMethod('POST') ? UPDATE : READ);
        Config::checkReAuthenticationOrRedirect();

        if ($request->isMethod('POST')) {
            $form = $request->request;
            $rules = [];
            foreach (array_keys(Settings::ALERT_KINDS) as $kind) {
                $rules[$kind] = [
                    'auto' => ($form->all('rule_auto')[$kind] ?? '') === '1',
                    'urgency' => min(5, max(1, (int) ($form->all('rule_urgency')[$kind] ?? 3))),
                ];
            }
            $url = rtrim(trim($form->getString('url')), '/');
            if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) {
                Session::addMessageAfterRedirect('La URL de PRTG no es válida. No se guardó la configuración.', false, ERROR);
                return new RedirectResponse($request->getBaseUrl() . $request->getPathInfo(), 303);
            }
            try {
                Settings::save([
                    'url' => $url,
                    'verify_ssl' => $form->getBoolean('verify_ssl'),
                    'timeout' => min(120, max(3, $form->getInt('timeout', 15))),
                    'refresh_seconds' => min(3600, max(15, $form->getInt('refresh_seconds', 60))),
                    'entities_id' => max(0, $form->getInt('entities_id')),
                    'itilcategories_id' => max(0, $form->getInt('itilcategories_id')),
                    'groups_id_assign' => max(0, $form->getInt('groups_id_assign')),
                    'users_id_requester' => max(0, $form->getInt('users_id_requester')),
                    'impact' => min(5, max(1, $form->getInt('impact', 3))),
                    'auto_enabled' => $form->getBoolean('auto_enabled'),
                    'cron_minutes' => min(1440, max(1, $form->getInt('cron_minutes', 5))),
                    'min_priority' => min(5, max(1, $form->getInt('min_priority', 1))),
                    'auto_followup' => $form->getBoolean('auto_followup'),
                    'auto_ack' => $form->getBoolean('auto_ack'),
                    'rules' => $rules,
                ]);
                $key = trim($form->getString('api_key'));
                if ($key !== '') {
                    Settings::saveApiKey($key);
                } elseif ($form->getBoolean('clear_api_key')) {
                    Settings::saveApiKey('');
                }
                Tree::clearCache();
                Session::addMessageAfterRedirect('Configuración de PRTG guardada.');
            } catch (JsonException) {
                Session::addMessageAfterRedirect('No se pudo guardar la configuración de PRTG.', false, ERROR);
            }
            return new RedirectResponse($request->getBaseUrl() . $request->getPathInfo(), 303);
        }

        $task = new CronTask();
        $has_task = $task->getFromDBbyName(AlarmSync::class, AlarmSync::TASK);
        Html::header('PRTG', $request->getRequestUri(), 'config', 'plugin');
        TemplateRenderer::getInstance()->display('@prtg/config.html.twig', [
            'settings' => Settings::get(),
            'has_key' => Settings::apiKey() !== '',
            'kinds' => Settings::ALERT_KINDS,
            'editable' => Session::haveRight('config', UPDATE),
            'task_url' => $has_task ? CronTask::getFormURLWithID($task->getID()) : null,
            'task_last_run' => $has_task ? $task->fields['lastrun'] : null,
        ]);
        Html::footer();
        return new Response();
    }

    #[Route('/config/test', name: 'config_test', methods: ['POST'])]
    public function test(Request $request): JsonResponse
    {
        Session::checkCentralAccess();
        Session::checkRight('config', UPDATE);
        $data = json_decode($request->getContent(), true);
        $data = is_array($data) ? $data : [];
        $log = [];
        $add = static function (string $level, string $text, ?float $start = null) use (&$log): void {
            $log[] = ['level' => $level, 'text' => $text, 'ms' => $start === null ? null : (int) round((microtime(true) - $start) * 1000)];
        };

        $override = [
            'url' => trim((string) ($data['url'] ?? '')),
            'verify_ssl' => (bool) ($data['verify_ssl'] ?? false),
            'timeout' => (int) ($data['timeout'] ?? 15),
        ];
        $typed_key = trim((string) ($data['api_key'] ?? ''));
        $override['api_key'] = $typed_key !== '' ? $typed_key : Settings::apiKey();
        $client = Settings::client($override);

        $add('info', sprintf('Probando %s (verificación TLS %s, tiempo máximo %d s)…',
            $override['url'] ?: '(sin URL)', $override['verify_ssl'] ? 'activada' : 'desactivada', max(3, $override['timeout'])));
        $add('info', $typed_key !== '' ? 'Se usa la clave de API escrita en el formulario.' : 'Se usa la clave de API guardada.');
        if (!$client->isConfigured()) {
            $add('error', 'Falta la URL o la clave de API de PRTG.');
            return new JsonResponse(['ok' => false, 'log' => $log]);
        }

        $ok = true;
        try {
            $start = microtime(true);
            $status = $client->status();
            $add('ok', sprintf('Conexión correcta con PRTG %s. Reloj del servidor: %s.', $status['Version'] ?? '?', $status['Clock'] ?? '?'), $start);
            $readonly = filter_var($status['ReadOnlyUser'] ?? false, FILTER_VALIDATE_BOOL);
            $can_ack = filter_var($status['ReadOnlyAllowAcknowledge'] ?? false, FILTER_VALIDATE_BOOL);
            if ($readonly && !$can_ack) {
                $add('warn', 'El usuario de la clave es de solo lectura y no puede confirmar alarmas (acknowledge).');
            } else {
                $add('ok', $readonly ? 'Usuario de solo lectura con permiso para confirmar alarmas.' : 'El usuario puede confirmar alarmas.');
            }

            $start = microtime(true);
            $raw = Tree::raw(true, $client);
            $add('ok', sprintf('Datos obtenidos: %d grupos, %d dispositivos y %d sensores.',
                count($raw['groups']), count($raw['devices']), count($raw['sensors'])), $start);
            $nodes = Tree::build($raw);
            $counts = $nodes[0]['counts'];
            $add('info', sprintf('Estado actual: %d fallo, %d fallo parcial, %d advertencia, %d inusual, %d confirmados, %d pausados, %d OK.',
                $counts['down'], $counts['partial'], $counts['warning'], $counts['unusual'], $counts['ack'], $counts['paused'], $counts['up']));
            if ($typed_key === '' && $override['url'] === Settings::get()['url']) {
                Tree::clearCache();
            }
        } catch (Throwable $e) {
            $ok = false;
            $add('error', $e->getMessage(), $start ?? null);
            if (str_contains($e->getMessage(), 'SSL') || str_contains($e->getMessage(), 'certificate')) {
                $add('warn', 'Si PRTG usa un certificado autofirmado, desactiva «Verificar el certificado TLS».');
            }
        }

        $settings = Settings::get();
        $entity = new Entity();
        if (!$entity->getFromDB($settings['entities_id'])) {
            $add('warn', 'La entidad configurada para las incidencias no existe.');
        }
        if ($settings['itilcategories_id'] && !(new ITILCategory())->getFromDB($settings['itilcategories_id'])) {
            $add('warn', 'La categoría ITIL por defecto no existe.');
        }
        if ($settings['groups_id_assign'] && !(new Group())->getFromDB($settings['groups_id_assign'])) {
            $add('warn', 'El grupo asignado no existe.');
        }
        if ($settings['users_id_requester'] && !(new User())->getFromDB($settings['users_id_requester'])) {
            $add('warn', 'El usuario solicitante/autor configurado no existe.');
        }
        $task = new CronTask();
        if (!$task->getFromDBbyName(AlarmSync::class, AlarmSync::TASK)) {
            $add('error', 'No se encontró la acción automática «prtgalarms». Reinstala el plugin.');
            $ok = false;
        } else {
            $add($settings['auto_enabled'] ? 'ok' : 'info', sprintf(
                'Acción automática «prtgalarms»: %s, cada %d min. Última ejecución: %s.',
                (int) $task->fields['state'] === CronTask::STATE_DISABLE ? 'desactivada' : 'activa',
                intdiv((int) $task->fields['frequency'], 60), $task->fields['lastrun'] ?: 'nunca',
            ));
        }
        $add($ok ? 'ok' : 'error', $ok ? 'Prueba completada sin errores.' : 'La prueba terminó con errores.');
        return new JsonResponse(['ok' => $ok, 'log' => $log]);
    }
}
