<?php
/**
 * Router – URL-Pattern-Matching und Dispatch
 *
 * Unterstützt {placeholder}-Segmente in URL-Mustern und übergibt sie
 * als assoziatives Array an den Handler.
 *
 * Beispiel:
 *   $router->add('GET', '/basket/{sid}/push/{itemId}/{image}', [$handler, 'pushItem']);
 *   // Bei GET /basket/abc123/push/B10-045/cover.jpg ruft auf:
 *   // $handler->pushItem(['sid'=>'abc123','itemId'=>'B10-045','image'=>'cover.jpg'])
 *
 * Handler-Signatur: function(array $params): void
 * Der Handler ist selbst für den JSON-Output und den HTTP-Statuscode verantwortlich.
 */
class Router
{
    private Logger $logger;

    /** @var array{method:string, pattern:string, regex:string, keys:string[], handler:callable}[] */
    private array $routes = [];

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
    }

    /**
     * Registriert eine Route.
     *
     * @param string   $method  HTTP-Methode (GET, POST, DELETE, …)
     * @param string   $pattern URL-Muster mit optionalen {placeholder}
     * @param callable $handler Callable (z. B. [$object, 'methodName'])
     */
    public function add(string $method, string $pattern, callable $handler): void
    {
        // {placeholder} in benannte Regex-Gruppen umwandeln
        $keys  = [];
        $regex = preg_replace_callback('/\{(\w+)\}/', function ($m) use (&$keys) {
            $keys[] = $m[1];
            // Erlaubt alphanumerische Zeichen, Bindestrich, Unterstrich, Punkt, Slash
            // (Slash für den image-Parameter in /push/{itemId}/{image})
            return '([^/]+)';
        }, $pattern);

        $this->routes[] = [
            'method'  => strtoupper($method),
            'pattern' => $pattern,
            'regex'   => '#^' . $regex . '$#',
            'keys'    => $keys,
            'handler' => $handler,
        ];

        $this->logger->debug('Route registriert', ['method' => $method, 'pattern' => $pattern]);
    }

    /**
     * Findet die passende Route und ruft den Handler auf.
     * Gibt 404 zurück wenn keine Route passt, 405 bei falscher Methode.
     */
    public function dispatch(string $method, string $path): void
    {
        $method       = strtoupper($method);
        $methodExists = false;

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }

            // Pfad passt – jetzt Methode prüfen
            if ($route['method'] !== $method) {
                $methodExists = true;
                continue;
            }

            // URL-Parameter extrahieren
            $params = [];
            foreach ($route['keys'] as $i => $key) {
                $params[$key] = urldecode($matches[$i + 1]);
            }

            $this->logger->debug('Route gefunden', [
                'pattern' => $route['pattern'],
                'params'  => $params,
            ]);

            // Handler aufrufen
            call_user_func($route['handler'], $params);
            return;
        }

        // Kein Match
        if ($methodExists) {
            $this->logger->warning('405 Method Not Allowed', ['method' => $method, 'path' => $path]);
            http_response_code(405);
            echo json_encode(['error' => 'Method Not Allowed']);
        } else {
            $this->logger->warning('404 Not Found', ['method' => $method, 'path' => $path]);
            http_response_code(404);
            echo json_encode(['error' => 'Not Found', 'path' => $path]);
        }
    }
}
