<?php

declare(strict_types=1);

namespace Panel\Http;

/**
 * Roteador HTTP com padrões no formato /apps/{id}.
 */
final class Router
{
    /**
     * @var array<string, array<int, array{pattern: string, handler: callable}>>
     */
    private array $routes = [];

    /** @var array<string, array{regex: string, names: list<string>}> */
    private array $compiled = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function add(string $method, string $pattern, callable $handler): void
    {
        $method = strtoupper($method);
        $this->routes[$method][] = ['pattern' => $pattern, 'handler' => $handler];
    }

    public function dispatch(Request $request): Response
    {
        $path = $request->path;
        $allowed = [];

        foreach ($this->routes[$request->method] ?? [] as $route) {
            ['regex' => $regex, 'names' => $names] = $this->compile($route['pattern']);

            if (preg_match($regex, $path, $matches) !== 1) {
                continue;
            }

            $parameters = [];

            foreach ($names as $index => $name) {
                $parameters[$name] = $matches[$index + 1] ?? '';
            }

            return ($route['handler'])($request, $parameters);
        }

        foreach (array_keys($this->routes) as $method) {
            foreach ($this->routes[$method] as $route) {
                ['regex' => $regex] = $this->compile($route['pattern']);

                if (preg_match($regex, $path) === 1) {
                    $allowed[] = $method;
                }
            }
        }

        if ($allowed !== []) {
            return Response::json(
                ['status' => 'error', 'message' => 'Método não permitido.'],
                405
            )->withHeader('Allow', implode(', ', array_unique($allowed)));
        }

        return Response::json(
            ['status' => 'error', 'message' => 'Recurso não encontrado.'],
            404
        );
    }

    /**
     * @return array{regex: string, names: list<string>}
     */
    private function compile(string $pattern): array
    {
        if (isset($this->compiled[$pattern])) {
            return $this->compiled[$pattern];
        }

        $names = [];
        $regex = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            static function (array $matches) use (&$names): string {
                $names[] = $matches[1];

                return '([^/]+)';
            },
            $pattern
        );

        $this->compiled[$pattern] = ['regex' => '#^' . $regex . '$#', 'names' => $names];

        return $this->compiled[$pattern];
    }
}
