<?php

namespace GlpiPlugin\Prtg;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/** Minimal client for the PRTG classic HTTP API authenticated with an API key. */
final class Client
{
    public const STATUS = [
        1 => ['label' => 'Desconocido', 'kind' => 'unknown'],
        2 => ['label' => 'Recopilando', 'kind' => 'unknown'],
        3 => ['label' => 'OK', 'kind' => 'up'],
        4 => ['label' => 'Advertencia', 'kind' => 'warning'],
        5 => ['label' => 'Fallo', 'kind' => 'down'],
        6 => ['label' => 'Sin sonda', 'kind' => 'unknown'],
        7 => ['label' => 'Pausado por el usuario', 'kind' => 'paused'],
        8 => ['label' => 'Pausado por dependencia', 'kind' => 'paused'],
        9 => ['label' => 'Pausado por horario', 'kind' => 'paused'],
        10 => ['label' => 'Inusual', 'kind' => 'unusual'],
        11 => ['label' => 'Pausado por licencia', 'kind' => 'paused'],
        12 => ['label' => 'Pausado temporalmente', 'kind' => 'paused'],
        13 => ['label' => 'Fallo confirmado', 'kind' => 'ack'],
        14 => ['label' => 'Fallo parcial', 'kind' => 'partial'],
    ];

    /** Statuses that PRTG accepts for automatic acknowledgement. */
    public const ACKNOWLEDGEABLE = [5, 14];

    /** Statuses that users can acknowledge or re-acknowledge manually. */
    public const ACKNOWLEDGEABLE_MANUAL = [5, 13, 14];

    private readonly string $url;

    public function __construct(
        string $url,
        private readonly string $apiKey,
        private readonly bool $verifySsl = false,
        private readonly int $timeout = 15,
    ) {
        $this->url = rtrim(trim($url), '/');
    }

    public function baseUrl(): string
    {
        return $this->url;
    }

    public function isConfigured(): bool
    {
        return $this->url !== '' && $this->apiKey !== '';
    }

    public function status(): array
    {
        return $this->json('/api/status.json');
    }

    /** @return list<array<string, mixed>> */
    public function table(string $content, array $columns, array $params = []): array
    {
        $data = $this->json('/api/table.json', ['content' => $content, 'columns' => implode(',', $columns), 'count' => 50000] + $params);
        if (!isset($data[$content]) || !is_array($data[$content])) {
            throw new RuntimeException(sprintf('PRTG no devolvió la tabla «%s».', $content));
        }
        return $data[$content];
    }

    public function sensorDetails(int $id): array
    {
        return $this->json('/api/getsensordetails.json', ['id' => $id])['sensordata'] ?? [];
    }

    public function acknowledge(int $sensorId, string $message, int $minutes): void
    {
        $params = ['id' => $sensorId, 'ackmsg' => $message];
        if ($minutes > 0) {
            $params['duration'] = $minutes;
        }
        $this->request('/api/acknowledgealarm.htm', $params);
    }

    public function objectUrl(string $kind, int $id): string
    {
        $page = match ($kind) {
            'sensor' => 'sensor.htm',
            'device' => 'device.htm',
            'probe' => 'probenode.htm',
            default => 'group.htm',
        };
        return $this->url . '/' . $page . '?id=' . $id;
    }

    private function json(string $path, array $params = []): array
    {
        $body = $this->request($path, $params);
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new RuntimeException('PRTG devolvió una respuesta que no es JSON válido.');
        }
        return $data;
    }

    private function request(string $path, array $params): string
    {
        if ($this->url === '' || !preg_match('#^https?://#i', $this->url)) {
            throw new RuntimeException('La URL de PRTG no está configurada o no empieza por http:// o https://.');
        }
        if ($this->apiKey === '') {
            throw new RuntimeException('La clave de API de PRTG no está configurada.');
        }
        try {
            $response = (new HttpClient([
                'verify' => $this->verifySsl,
                'timeout' => max(3, $this->timeout),
                'connect_timeout' => min(10, max(3, $this->timeout)),
                'http_errors' => false,
                'proxy' => '',
            ]))->get($this->url . $path, [
                'query' => $params + ['apitoken' => $this->apiKey],
                'headers' => ['Accept' => 'application/json, text/xml;q=0.9, */*;q=0.5'],
            ]);
        } catch (ConnectException $e) {
            throw new RuntimeException('No se pudo conectar con PRTG: ' . $this->clean($e->getMessage()), 0, $e);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Error de comunicación con PRTG: ' . $this->clean($e->getMessage()), 0, $e);
        }
        $code = $response->getStatusCode();
        $body = (string) $response->getBody();
        if ($code === 401 || $code === 403) {
            throw new RuntimeException(sprintf('PRTG rechazó la clave de API (HTTP %d). Revisa la clave y los permisos del usuario.', $code));
        }
        if ($code >= 400) {
            $message = preg_match('#<error>(.*?)</error>#s', $body, $match) ? html_entity_decode(strip_tags($match[1])) : trim(strip_tags($body));
            throw new RuntimeException(sprintf('PRTG respondió con HTTP %d: %s', $code, mb_substr($message ?: 'sin detalle', 0, 300)));
        }
        return $body;
    }

    private function clean(string $message): string
    {
        $message = preg_replace('/apitoken=[^&\s]+/i', 'apitoken=***', $message) ?? $message;
        return str_replace($this->apiKey, '***', mb_substr($message, 0, 400));
    }
}
