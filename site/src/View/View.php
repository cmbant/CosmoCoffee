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
        $this->twig->addFilter(new TwigFilter('short_authors', [self::class, 'shortAuthors']));
        $this->twig->addFilter(new TwigFilter('ago', [self::class, 'ago']));
        $this->twig->addFilter(new TwigFilter('filesize', [self::class, 'filesize']));
        $this->twig->addFunction(new TwigFunction('page_url', [self::class, 'pageUrl']));
    }

    /**
     * Compact author list: drop "(affiliation)" parts and keep the first $max authors, e.g. "A, B, C … (+40 more)".
     * Collaboration credits "(for the X Collaboration)" are kept, a fully parenthesised legacy byline is unwrapped,
     * and the original text is returned if stripping would leave nothing.
     */
    public static function shortAuthors(?string $authors, int $max = 6): string
    {
        $orig = trim((string) $authors);
        $a = $orig;
        if ($a !== '' && $a[0] === '(' && self::closingParen($a, 0) === strlen($a) - 1) {
            $a = trim(substr($a, 1, -1));
        }
        // A numbered affiliation tail follows a name with a numbered suffix and starts with an institution.
        $a = preg_replace(
            '/(?<=\d\))\s*,\s*\(\d+(?:,\s*\d+)*\)\s+[^,()]*\b'
                . '(?:department|dept|departamento|dipartimento|universit\p{L}*|institut\p{L}*|laborator\p{L}*|observator\p{L}*|college)\b.*$/ius',
            '',
            $a,
        ) ?? $a;
        do {
            $a = preg_replace_callback('/\s*\(([^()\x01\x02]*)\)/u', static function (array $m): string {
                if (preg_match('/collaboration|consortium|^\s*(for|on behalf)\b/i', $m[1])) {
                    return ' ' . "\x01" . str_replace(',', "\x03", trim($m[1])) . "\x02";
                }
                return '';
            }, $a, -1, $n) ?? $a;
        } while ($n > 0);
        $list = array_values(array_filter(array_map('trim', explode(',', $a)), static fn ($x) => $x !== ''));
        if (!$list) {
            return $orig;
        }
        $out = implode(', ', $list);
        if (count($list) > $max + 1) {
            $visible = implode(', ', array_slice($list, 0, $max));
            preg_match_all('/\x01[^\x02]*\x02/', $out, $credits);
            preg_match_all('/\x01[^\x02]*\x02/', $visible, $visibleCredits);
            $omittedCredits = array_diff(array_unique($credits[0]), $visibleCredits[0]);
            $out = $visible . ' … (+' . (count($list) - $max) . ' more)';
            if ($omittedCredits) {
                $out .= ' ' . implode(' ', $omittedCredits);
            }
        }
        return str_replace(["\x01", "\x02", "\x03"], ['(', ')', ','], $out);
    }

    private static function closingParen(string $s, int $open): int
    {
        for ($i = $open, $d = 0, $n = strlen($s); $i < $n; $i++) {
            $d += $s[$i] === '(' ? 1 : ($s[$i] === ')' ? -1 : 0);
            if ($d === 0) {
                return $i;
            }
        }
        return -1;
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
