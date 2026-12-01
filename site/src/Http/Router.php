<?php
declare(strict_types=1);

namespace Cosmo\Http;

/**
 * Minimal router: exact or pattern paths with {name} / {name:regex} placeholders.
 */
final class Router
{
    /** @var list<array{methods:list<string>,regex:string,handler:callable,name:string}> */
    private array $routes = [];

    /** @param string|list<string> $methods */
    public function add(string|array $methods, string $pattern, callable $handler): void
    {
        $methods = (array) $methods;
        if (in_array('GET', $methods, true) && !in_array('HEAD', $methods, true)) {
            $methods[] = 'HEAD';
        }
        $regex = self::compile($pattern);
        $this->routes[] = ['methods' => $methods, 'regex' => '#^' . $regex . '$#D', 'handler' => $handler, 'name' => $pattern];
    }

    /** Turn "/a/{id:\\d+}/{name}" into a regex; placeholder regexes may contain balanced braces. */
    private static function compile(string $pattern): string
    {
        $out = '';
        $i = 0;
        $n = strlen($pattern);
        while ($i < $n) {
            if ($pattern[$i] !== '{') {
                $out .= preg_quote($pattern[$i], '#');
                $i++;
                continue;
            }
            $depth = 1;
            $j = $i + 1;
            while ($j < $n && $depth > 0) {
                $depth += $pattern[$j] === '{' ? 1 : ($pattern[$j] === '}' ? -1 : 0);
                $j++;
            }
            $inner = substr($pattern, $i + 1, $j - $i - 2);
            [$name, $re] = array_pad(explode(':', $inner, 2), 2, '[^/]+');
            $out .= '(?P<' . $name . '>' . $re . ')';
            $i = $j;
        }
        return $out;
    }

    public function get(string $pattern, callable $h): void
    {
        $this->add('GET', $pattern, $h);
    }

    public function post(string $pattern, callable $h): void
    {
        $this->add('POST', $pattern, $h);
    }

    /**
     * @return array{handler:callable,params:array<string,string>,route:string}
     * @throws HttpException 404 / 405
     */
    public function match(string $method, string $path): array
    {
        $allowed = [];
        foreach ($this->routes as $r) {
            if (!preg_match($r['regex'], $path, $m)) {
                continue;
            }
            if (!in_array($method, $r['methods'], true)) {
                $allowed = array_merge($allowed, $r['methods']);
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            return ['handler' => $r['handler'], 'params' => $params, 'route' => $r['name']];
        }
        if ($allowed) {
            throw new HttpException(405, 'Method not allowed', ['Allow' => implode(', ', array_unique($allowed))]);
        }
        throw HttpException::notFound();
    }
}
