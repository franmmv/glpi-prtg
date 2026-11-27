<?php

namespace GlpiPlugin\Prtg\Controller;

use Glpi\Application\View\TemplateRenderer;
use Glpi\DependencyInjection\PublicService;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Prtg\Client;
use GlpiPlugin\Prtg\Menu;
use GlpiPlugin\Prtg\Settings;
use GlpiPlugin\Prtg\Tickets;
use GlpiPlugin\Prtg\Tree;
use Html;
use ITILCategory;
use Session;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;
use Ticket;

final class MonitorController implements PublicService
{
    #[Route('/monitor', name: 'monitor', methods: ['GET'])]
    public function index(Request $request): Response
    {
        Session::checkCentralAccess();
        if (!Settings::canView()) {
            throw new AccessDeniedHttpException();
        }

        $settings = Settings::get();
        $client = Settings::client();
        $user_name = trim(sprintf('%s %s', (string) ($_SESSION['glpifirstname'] ?? ''), (string) ($_SESSION['glpirealname'] ?? '')));
        if ($user_name === '') {
            $user_name = (string) ($_SESSION['glpiname'] ?? '');
        }

        Html::header('PRTG', $request->getRequestUri(), 'tools', Menu::class);
        TemplateRenderer::getInstance()->display('@prtg/monitor.html.twig', [
            'configured' => $client->isConfigured(),
            'settings' => $settings,
            'prtg_url' => $client->baseUrl(),
            'categories' => Tree::categories(),
            'ack_durations' => Settings::ACK_DURATIONS,
            'can_config' => Session::haveRight('config', READ),
            'can_create_ticket' => Settings::canCreateTicket(),
            'can_ack' => Settings::canAcknowledge(),
            'can_categorize' => Settings::canCategorize(),
            'ticket_form_url' => Ticket::getFormURL(),
            'user_name' => $user_name,
        ]);
        Html::footer();
        return new Response();
    }

    #[Route('/api/tree', name: 'api_tree', methods: ['GET'])]
    public function tree(Request $request): JsonResponse
    {
        $this->checkView();
        $client = Settings::client();
        if (!$client->isConfigured()) {
            return new JsonResponse(['error' => 'PRTG no está configurado. Define la URL y la clave de API en la configuración del plugin.'], 400);
        }
        try {
            $data = Tree::load($request->query->getBoolean('force'));
            $data['prtg_url'] = $client->baseUrl();
            return new JsonResponse($data);
        } catch (Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], 502);
        }
    }

    #[Route('/api/node/{id}', name: 'api_node', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function node(int $id): JsonResponse
    {
        $this->checkView();
        try {
            $tree = Tree::load(false);
            if (!isset($tree['nodes'][$id])) {
                return new JsonResponse(['error' => 'No se encontró el nodo en PRTG.'], 404);
            }
            $node = $tree['nodes'][$id];
            $client = Settings::client();
            return new JsonResponse([
                'node' => $node,
                'path' => Tree::path($tree['nodes'], $id),
                'prtg_url' => $client->objectUrl($node['kind'], $id),
                'history' => $node['kind'] === 'device' ? Tickets::history($id) : [],
            ]);
        } catch (Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], 502);
        }
    }

    #[Route('/api/sensor/{id}', name: 'api_sensor', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function sensor(int $id): JsonResponse
    {
        $this->checkView();
        try {
            $details = Settings::client()->sensorDetails($id);
            return new JsonResponse(['details' => $details]);
        } catch (Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], 502);
        }
    }

    #[Route('/api/node/{id}/category', name: 'api_node_category', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function saveCategory(int $id, Request $request): JsonResponse
    {
        global $DB;
        $this->checkView();
        if (!Settings::canCategorize()) {
            return new JsonResponse(['error' => 'No tienes permiso para asociar categorías ITIL a los nodos.'], 403);
        }
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'Petición no válida.'], 400);
        }
        $category_id = max(0, (int) ($payload['itilcategories_id'] ?? 0));
        if ($category_id > 0 && !(new ITILCategory())->getFromDB($category_id)) {
            return new JsonResponse(['error' => 'La categoría ITIL seleccionada no existe.'], 400);
        }
        $kind = (string) ($payload['kind'] ?? 'device');
        if (!in_array($kind, ['root', 'probe', 'group', 'device'], true)) {
            $kind = 'device';
        }
        $name = mb_substr(trim((string) ($payload['name'] ?? '')), 0, 255);
        if ($category_id === 0) {
            $DB->delete(Settings::NODES, ['prtg_id' => $id]);
        } else {
            $DB->updateOrInsert(Settings::NODES, [
                'kind' => $kind,
                'name' => $name,
                'itilcategories_id' => $category_id,
                'date_mod' => date('Y-m-d H:i:s'),
            ], ['prtg_id' => $id]);
        }

        try {
            $tree = Tree::load(false);
            $effective = [];
            foreach ($tree['nodes'] as $node_id => $node) {
                $effective[$node_id] = [
                    'category' => $node['category'],
                    'category_effective' => $node['category_effective'],
                ];
            }
            return new JsonResponse(['ok' => true, 'categories' => $effective]);
        } catch (Throwable) {
            return new JsonResponse(['ok' => true]);
        }
    }

    #[Route('/api/acknowledge', name: 'api_acknowledge', methods: ['POST'])]
    public function acknowledge(Request $request): JsonResponse
    {
        $this->checkView();
        if (!Settings::canAcknowledge()) {
            return new JsonResponse(['error' => 'No tienes permiso para confirmar alarmas en PRTG.'], 403);
        }
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'Petición no válida.'], 400);
        }
        $ids = array_values(array_unique(array_filter(
            array_map('intval', is_array($payload['sensor_ids'] ?? null) ? $payload['sensor_ids'] : []),
            static fn($v) => $v > 0,
        )));
        if ($ids === []) {
            return new JsonResponse(['error' => 'Selecciona al menos un sensor en alarma.'], 400);
        }
        $minutes = max(0, min(525600, (int) ($payload['minutes'] ?? 60)));
        $message = trim((string) ($payload['message'] ?? ''));
        if ($message === '') {
            $user = trim(sprintf('%s %s', (string) ($_SESSION['glpifirstname'] ?? ''), (string) ($_SESSION['glpirealname'] ?? '')));
            $message = 'Confirmado desde GLPI' . ($user !== '' ? ' por ' . $user : '');
        }

        $client = Settings::client();
        $acknowledged = [];
        $errors = [];
        foreach ($ids as $sensor_id) {
            try {
                $client->acknowledge($sensor_id, $message, $minutes);
                $acknowledged[] = $sensor_id;
            } catch (Throwable $e) {
                $errors[] = sprintf('Sensor #%d: %s', $sensor_id, $e->getMessage());
            }
        }
        if ($acknowledged !== []) {
            Tree::clearCache();
        }
        if ($acknowledged === [] && $errors !== []) {
            return new JsonResponse(['error' => implode(' | ', $errors)], 502);
        }
        return new JsonResponse([
            'ok' => $errors === [],
            'acknowledged' => $acknowledged,
            'errors' => $errors,
        ]);
    }

    #[Route('/api/ticket', name: 'api_ticket', methods: ['POST'])]
    public function createTicket(Request $request): JsonResponse
    {
        $this->checkView();
        if (!Settings::canCreateTicket()) {
            return new JsonResponse(['error' => 'No tienes permiso para crear incidencias en GLPI.'], 403);
        }
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'Petición no válida.'], 400);
        }

        $device_id = (int) ($payload['device_id'] ?? 0);
        if ($device_id <= 0) {
            return new JsonResponse(['error' => 'Falta indicar el dispositivo de PRTG.'], 400);
        }

        try {
            $tree = Tree::load(false);
            $device = $tree['nodes'][$device_id] ?? null;
            if (!is_array($device) || $device['kind'] !== 'device') {
                return new JsonResponse(['error' => 'No se encontró el dispositivo en PRTG.'], 404);
            }
            $requested_ids = array_map('intval', is_array($payload['sensor_ids'] ?? null) ? $payload['sensor_ids'] : []);
            $sensors = [];
            if ($requested_ids !== []) {
                foreach ($device['sensors'] as $sensor) {
                    if (in_array($sensor['id'], $requested_ids, true)) {
                        $sensors[] = $sensor;
                    }
                }
            } else {
                foreach ($device['sensors'] as $sensor) {
                    if (Settings::alertKind((int) $sensor['status']) !== null) {
                        $sensors[] = $sensor;
                    }
                }
            }

            $path = Tree::path($tree['nodes'], $device_id);
            $mode = (string) ($payload['mode'] ?? 'create');
            $notes = (string) ($payload['notes'] ?? '');
            $ticket_id = (int) ($payload['ticket_id'] ?? 0);

            if ($mode === 'followup' && $ticket_id > 0) {
                if (!Tickets::isOpen($ticket_id)) {
                    return new JsonResponse(['error' => sprintf('La incidencia #%d ya no está abierta.', $ticket_id)], 409);
                }
                Tickets::followup($ticket_id, $device, $path, $sensors, $notes, 'manual');
            } elseif ($mode === 'link') {
                if ($ticket_id <= 0) {
                    return new JsonResponse(['error' => 'Indica el número de incidencia de GLPI que quieres vincular.'], 400);
                }
                Tickets::linkExisting($ticket_id, $device, $path, $sensors, $notes, !empty($payload['link_followup']), 'manual');
            } else {
                $category_id = array_key_exists('itilcategories_id', $payload)
                    ? max(0, (int) $payload['itilcategories_id'])
                    : (int) ($device['category_effective'] ?? 0);
                if ($category_id > 0 && !(new ITILCategory())->getFromDB($category_id)) {
                    return new JsonResponse(['error' => 'La categoría ITIL seleccionada no existe.'], 400);
                }
                $ticket_id = Tickets::create($device, $path, $sensors, [
                    'name' => (string) ($payload['name'] ?? ''),
                    'itilcategories_id' => $category_id,
                    'urgency' => isset($payload['urgency']) ? (int) $payload['urgency'] : null,
                    'notes' => $notes,
                ], 'manual');
            }

            $ack_errors = [];
            if (!empty($payload['ack']) && Settings::canAcknowledge()) {
                $minutes = max(0, min(525600, (int) ($payload['ack_minutes'] ?? 60)));
                $client = Settings::client();
                $acked = false;
                foreach ($sensors as $sensor) {
                    if (in_array((int) $sensor['status'], Client::ACKNOWLEDGEABLE, true)) {
                        try {
                            $client->acknowledge($sensor['id'], sprintf('Incidencia GLPI #%d', $ticket_id), $minutes);
                            $acked = true;
                        } catch (Throwable $e) {
                            $ack_errors[] = $sensor['name'] . ': ' . $e->getMessage();
                        }
                    }
                }
                if ($acked) {
                    Tree::clearCache();
                }
            }

            return new JsonResponse([
                'ok' => true,
                'ticket_id' => $ticket_id,
                'ticket_url' => Ticket::getFormURLWithID($ticket_id),
                'mode' => in_array($mode, ['followup', 'link'], true) ? $mode : 'create',
                'ack_errors' => $ack_errors,
                'open_tickets' => Tickets::openByDevice([$device_id])[$device_id] ?? [],
                'history' => Tickets::history($device_id),
            ]);
        } catch (Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }

    private function checkView(): void
    {
        Session::checkCentralAccess();
        if (!Settings::canView()) {
            throw new AccessDeniedHttpException();
        }
    }
}
