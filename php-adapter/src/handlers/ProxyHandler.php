<?php
/**
 * ProxyHandler – Leitet Anfragen transparent an das Spring-Boot-Backend weiter.
 *
 * Wird verwendet für alle Endpunkte, die der PHP-Adapter nicht selbst implementiert
 * (z. B. /users/*, /users/login, /users/logout, Registrierung, Passwort-Reset).
 *
 * Das ermöglicht, den PHP-Adapter als einzige Backend-URL in der Drupal-Konfiguration
 * (dhs_adapter_restful_server) zu hinterlegen, während Spring Boot im Hintergrund
 * weiterläuft und Login/User-Endpunkte bedient.
 *
 * Weitergeleitet werden:
 *   - HTTP-Methode (GET, POST, …)
 *   - Authorization-Header (Bearer JWT, Basic Auth)
 *   - Content-Type-Header
 *   - Vollständiger Request-Body (für POST-Requests)
 *   - Query-String
 *
 * Rückgabe: HTTP-Statuscode und Response-Body des Spring-Boot-Backends.
 *
 * Konfiguration: 'springboot_url' in config.php
 *   z. B. 'https://adapter-alt.herzstiftung.de/'
 */
class ProxyHandler
{
    private string $springbootUrl;
    private Logger $logger;

    public function __construct(string $springbootUrl, Logger $logger)
    {
        $this->springbootUrl = rtrim($springbootUrl, '/');
        $this->logger        = $logger;
    }

    /**
     * Proxied den aktuellen Request zum Spring-Boot-Backend.
     *
     * Wird als Route-Handler aufgerufen: die URL-Parameter werden nicht
     * genutzt, stattdessen wird der originale REQUEST_URI weitergeleitet.
     *
     * @param array $params URL-Platzhalter aus dem Router (hier ungenutzt)
     */
    public function forward(array $params): void
    {
        // Originalen Pfad + Query-String aus dem Server-Request holen
        $uri      = $_SERVER['REQUEST_URI'] ?? '/';
        $path     = parse_url($uri, PHP_URL_PATH) ?? '/';
        $query    = $_SERVER['QUERY_STRING'] ?? '';

        // Unterverzeichnis-Prefix entfernen (identisch mit index.php-Logik)
        $basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
        if ($basePath !== '' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath));
        }
        if ($path === '' || $path === false) {
            $path = '/';
        }

        $targetUrl = $this->springbootUrl . $path . ($query !== '' ? '?' . $query : '');

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        $this->logger->info('Proxy → Spring Boot', [
            'method' => $method,
            'target' => $targetUrl,
        ]);

        // ─── cURL aufbauen ────────────────────────────────────────────────────

        $ch = curl_init($targetUrl);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,          // Antwort-Header mit abholen
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CUSTOMREQUEST  => $method,
        ]);

        // ─── Request-Header weiterleiten ──────────────────────────────────────

        $forwardHeaders = [];

        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if ($auth !== '') {
            $forwardHeaders[] = 'Authorization: ' . $auth;
        }

        $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
        if ($contentType !== '') {
            $forwardHeaders[] = 'Content-Type: ' . $contentType;
        } else {
            $forwardHeaders[] = 'Content-Type: application/json';
        }

        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        if ($accept !== '') {
            $forwardHeaders[] = 'Accept: ' . $accept;
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $forwardHeaders);

        // ─── Request-Body für POST/PUT/PATCH weiterleiten ─────────────────────

        if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $body = file_get_contents('php://input');
            if ($body !== false && $body !== '') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
                $this->logger->debug('Proxy: Body weitergeleitet', ['bytes' => strlen($body)]);
            }
        }

        // ─── Request ausführen ────────────────────────────────────────────────

        $rawResponse = curl_exec($ch);
        $httpCode    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize  = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $error       = curl_error($ch);
        curl_close($ch);

        if ($rawResponse === false || $error !== '') {
            $this->logger->error('Proxy: cURL-Fehler', ['error' => $error, 'target' => $targetUrl]);
            http_response_code(502);
            echo json_encode(['error' => 'Bad Gateway', 'detail' => $error]);
            $this->logger->response(502);
            return;
        }

        // Header und Body trennen
        $responseBody    = substr($rawResponse, $headerSize);
        $responseHeaders = substr($rawResponse, 0, $headerSize);

        $this->logger->info('Proxy ← Spring Boot', [
            'status'       => $httpCode,
            'body_bytes'   => strlen($responseBody),
        ]);

        // ─── Antwort weiterleiten ─────────────────────────────────────────────

        // Einige Antwort-Header des Backends übernehmen
        foreach (explode("\r\n", $responseHeaders) as $headerLine) {
            if (preg_match('/^(Content-Type|WWW-Authenticate|Location):/i', $headerLine)) {
                header($headerLine, false);
            }
        }

        http_response_code($httpCode ?: 502);
        echo $responseBody;
        $this->logger->response($httpCode ?: 502, 'via Spring-Boot-Proxy');
    }
}
