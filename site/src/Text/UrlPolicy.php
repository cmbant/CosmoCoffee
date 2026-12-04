<?php
declare(strict_types=1);

namespace Cosmo\Text;

/**
 * The single place that decides whether a user-supplied URL may be emitted, and how.
 *
 * Allowed: http, https, ftp, mailto, and scheme-less relative references. Everything else
 * (javascript:, data:, vbscript:, obfuscated variants ...) is rejected.
 */
final class UrlPolicy
{
    public const SELF_HOSTS = ['cosmocoffee.info', 'www.cosmocoffee.info'];
    private const SCHEMES = ['http', 'https', 'ftp', 'mailto'];

    public const KIND_SELF = 'self';
    public const KIND_EXTERNAL = 'external';
    public const KIND_MAIL = 'mail';

    /**
     * @return array{url:string, kind:string, scheme:string}|null null when the URL must not be used.
     *         `url` is plain (unescaped) text; escape it when putting it in an attribute.
     *         scheme is http/https/ftp/mailto, or '' for relative URLs.
     */
    public static function sanitize(string $raw): ?array
    {
        $u = trim($raw);
        if ($u === '' || strlen($u) > 2048) {
            return null;
        }
        // Control characters (tab/newline inside a scheme are the classic obfuscation), invisible
        // or exotic Unicode whitespace, and invalid UTF-8: reject outright. Browsers silently drop
        // tabs and newlines inside URLs, so these can never be legitimate here.
        $bad = preg_match('/[\x00-\x1f\x7f]|[\x{80}-\x{9f}\x{a0}\x{1680}\x{2000}-\x{200f}\x{2028}-\x{202f}\x{205f}-\x{206f}\x{3000}\x{feff}]/u', $u);
        if ($bad !== 0) { // 1 = found, false = invalid UTF-8
            return null;
        }
        // Spaces and a few characters that cannot appear raw in a URL are percent-encoded.
        $u = strtr($u, [' ' => '%20', '"' => '%22', '<' => '%3C', '>' => '%3E', '\\' => '%5C']);

        // Scheme detection on a de-obfuscated copy: decode entities, drop whitespace/control chars.
        $probe = html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $probe = preg_replace('/[\x00-\x20\x7f-\x9f]+/u', '', $probe) ?? '';
        $probeScheme = preg_match('~^([a-z][a-z0-9+.\-]*):~i', $probe, $m) === 1 ? strtolower($m[1]) : null;
        $realScheme = preg_match('~^([a-z][a-z0-9+.\-]*):~i', $u, $m) === 1 ? strtolower($m[1]) : null;
        if ($probeScheme !== $realScheme) {
            return null; // scheme only appears after entity decoding: obfuscation
        }
        if ($realScheme !== null && !in_array($realScheme, self::SCHEMES, true)) {
            return null;
        }

        if ($realScheme === 'mailto') {
            // mailto:addr[?subject=..]; the address part must look like an address.
            if (preg_match('/^mailto:[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+(?:\?[^\s]*)?$/i', $u) !== 1) {
                return null;
            }
            return ['url' => $u, 'kind' => self::KIND_MAIL, 'scheme' => 'mailto'];
        }

        if ($realScheme === 'http' || $realScheme === 'https' || $realScheme === 'ftp') {
            $parts = parse_url($u);
            $host = is_array($parts) ? strtolower((string)($parts['host'] ?? '')) : '';
            if ($host === '' || preg_match('/^(?:[\p{L}\p{N}._\-]+|\[[0-9a-f:.]+\])$/iu', $host) !== 1) {
                return null;
            }
            if ($realScheme !== 'ftp' && isset($parts['host']) && !isset($parts['port']) && !isset($parts['user'])
                && in_array($host, self::SELF_HOSTS, true)) {
                $rel = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
                if (isset($parts['query'])) {
                    $rel .= '?' . $parts['query'];
                }
                if (isset($parts['fragment'])) {
                    $rel .= '#' . $parts['fragment'];
                }
                return self::selfRelative($rel);
            }
            return ['url' => $u, 'kind' => self::KIND_EXTERNAL, 'scheme' => $realScheme];
        }

        // No scheme: a relative reference.
        if (str_starts_with($u, '//')) {
            return self::sanitize('https:' . $u); // protocol-relative: treat as external https
        }
        if (preg_match('/^www\.[a-z0-9\-]+\./i', $u) === 1) {
            return self::sanitize('http://' . $u);
        }
        return self::selfRelative($u);
    }

    /** @return array{url:string, kind:string, scheme:string} */
    private static function selfRelative(string $rel): array
    {
        // "http://cosmocoffee.info//evil.example/x" has path "//evil.example/x", which a browser would read
        // as protocol-relative (another host): collapse the leading slashes so it stays on this site.
        if (str_starts_with($rel, '//')) {
            $rel = '/' . ltrim($rel, '/');
        }
        // Legacy: http://cosmocoffee.info/files/X was served by /cosmo_files.php?file=X
        if (str_starts_with($rel, '/files/') && strlen($rel) > 7) {
            $rel = '/cosmo_files.php?file=' . substr($rel, 7);
        }
        // Drop phpBB session ids that leaked into pasted links, then tidy the query string.
        if (stripos($rel, 'sid=') !== false) {
            $rel = preg_replace('/([?&])sid=[0-9a-f]{32}(?=&|#|$)/i', '$1', $rel) ?? $rel;
            $rel = preg_replace(['/\?&+/', '/&{2,}/', '/[?&](?=#|$)/'], ['?', '&', ''], $rel) ?? $rel;
            $rel = $rel === '' ? '/' : $rel;
        }
        return ['url' => $rel, 'kind' => self::KIND_SELF, 'scheme' => ''];
    }

    /** Escape for HTML text and attribute values. */
    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Build an <a> element for a sanitized URL. $innerHtml is already-escaped HTML.
     * Email links have the exact shape BbcodeRenderer::hideEmails() looks for.
     *
     * @param array{url:string, kind:string, scheme:string} $link
     */
    public static function anchor(array $link, string $innerHtml): string
    {
        $href = self::esc($link['url']);
        return match ($link['kind']) {
            self::KIND_MAIL => '<a class="email" href="' . $href . '">' . $innerHtml . '</a>',
            self::KIND_SELF => '<a href="' . $href . '">' . $innerHtml . '</a>',
            default => '<a href="' . $href . '" rel="nofollow ugc noopener">' . $innerHtml . '</a>',
        };
    }
}
