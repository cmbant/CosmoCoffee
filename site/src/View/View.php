<?php
declare(strict_types=1);

namespace Cosmo\View;

use Cosmo\Http\Response;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class View
{
    public readonly Environment $twig;
    /** @var array<string,mixed> */
    private array $globals = [];

    public function __construct(string $templateDir, ?string $cacheDir, bool $debug = false)
    {
        $this->twig = new Environment(new FilesystemLoader($templateDir), [
            'cache' => $cacheDir ?: false,
            'autoescape' => 'html',
            'strict_variables' => $debug,
            'auto_reload' => true,
        ]);
        $this->twig->addFilter(new TwigFilter('date_utc', static fn ($t, string $f = 'j M Y, H:i') => $t ? gmdate($f, (int) $t) : ''));
        $this->twig->addFilter(new TwigFilter('ago', [self::class, 'ago']));
        $this->twig->addFilter(new TwigFilter('filesize', [self::class, 'filesize']));
        $this->twig->addFunction(new TwigFunction('page_url', [self::class, 'pageUrl']));
    }

    public function addGlobal(string $k, mixed $v): void
    {
        $this->globals[$k] = $v;
    }

    public function render(string $template, array $vars = [], int $status = 200): Response
    {
        return Response::html($this->fetch($template, $vars), $status);
    }

    public function fetch(string $template, array $vars = []): string
    {
        return $this->twig->render($template, $vars + $this->globals);
    }

    public static function ago(int|string|null $t, ?int $now = null): string
    {
        $t = (int) $t;
        if ($t <= 0) {
            return '';
        }
        $d = ($now ?? time()) - $t;
        return match (true) {
            $d < 3600 => max(1, intdiv($d, 60)) . ' min ago',
            $d < 86400 => intdiv($d, 3600) . ' h ago',
            $d < 86400 * 30 => intdiv($d, 86400) . ' days ago',
            default => gmdate('j M Y', $t),
        };
    }

    public static function filesize(int|string $bytes): string
    {
        $b = (int) $bytes;
        return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : ($b >= 1024 ? round($b / 1024) . ' KB' : $b . ' bytes');
    }

    /** Build "path?page=N" keeping other params; page 1 omits the parameter. */
    public static function pageUrl(string $path, int $page, array $params = []): string
    {
        if ($page > 1) {
            $params['page'] = $page;
        } else {
            unset($params['page']);
        }
        $params = array_filter($params, static fn ($v) => $v !== '' && $v !== null);
        return $path . ($params ? '?' . http_build_query($params) : '');
    }
}
