<?php
declare(strict_types=1);

namespace Cosmo\Text;

/**
 * Turns plain text (not yet escaped) into escaped HTML, linking bare URLs, www. hosts, email
 * addresses and arXiv identifiers. Port of the intent of make_clickable_cosmocoffee() in the
 * legacy includes/functions_cosmocoffee.php, including its lookbehinds (an id is not linked
 * when glued to other word characters, preceded by `/`, `.`, `-`, `[` ...).
 *
 * Never called on text inside [code], [url], [email], [img].
 */
final class Autolinker
{
    // Tail of a URL: no whitespace, no angle brackets/quotes, parentheses only when balanced.
    private const URL_TAIL = '(?>[^\s()\[\]<>"]|\([^\s()]*\)|\[\w*\])';
    private const OLD_ID = '[a-z][a-z.\-]{2,}/[0-9]{7}(?:v[0-9]{1,2})?';
    private const NEW_ID = '[0-9]{4}\.[0-9]{4,5}(?:v[0-9]{1,2})?';

    /** One alternation; exactly one named group is set per match. All quantifiers are possessive/atomic or bounded. */
    private const RE = '~
        \[(?:arxiv:)?(?<bnew>' . self::NEW_ID . ')\]
      | \[(?<bold>' . self::OLD_ID . ')\]
      | (?<!\w)(?<url>https?://' . self::URL_TAIL . '++)
      | (?<![\w.\-/@:])(?<www>www\.[a-z0-9\-]+(?:\.[a-z0-9\-]+)+(?:[/?\#]' . self::URL_TAIL . '*+)?)
      | (?<![\w.%+\-@/:=])(?<mail>[a-z0-9][a-z0-9._%+\-]*@[a-z0-9\-]+(?:\.[a-z0-9\-]+)+)
      | (?<![\[/.\-\w;])(?<pre>arxiv:)?(?<new>' . self::NEW_ID . ')\b(?!\.[0-9]|/)
      | (?<![\[/.\-\w;])(?<old>' . self::OLD_ID . ')\b
    ~xiu';

    /** Characters that end a sentence rather than a URL. */
    private const TRAILING = ".,;:!?'*";

    public static function link(string $text): string
    {
        if ($text === '' || !preg_match_all(self::RE, $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) {
            return UrlPolicy::esc($text);
        }
        $out = '';
        $pos = 0;
        foreach ($all as $m) {
            [$whole, $start] = $m[0];
            if (isset($m['url'][0]) || isset($m['www'][0])) {
                // Sentence punctuation after a URL belongs to the text, not the link.
                $whole = rtrim($whole, self::TRAILING);
            }
            $html = self::one($m, $whole);
            if ($html === null) {
                continue; // not linkable: stays plain text, emitted with the next gap
            }
            $out .= UrlPolicy::esc(substr($text, $pos, $start - $pos)) . $html;
            $pos = $start + strlen($whole);
        }
        return $out . UrlPolicy::esc(substr($text, $pos));
    }

    /** @param array<string, array{0:?string,1:int}> $m */
    private static function one(array $m, string $whole): ?string
    {
        $esc = UrlPolicy::esc(...);
        if (isset($m['bnew'][0])) {
            return '[<a href="https://arxiv.org/abs/' . $esc($m['bnew'][0]) . '">' . $esc($m['bnew'][0]) . '</a>]';
        }
        if (isset($m['bold'][0])) {
            return '[<a href="https://arxiv.org/abs/' . $esc($m['bold'][0]) . '">' . $esc($m['bold'][0]) . '</a>]';
        }
        if (isset($m['new'][0]) || isset($m['old'][0])) {
            $id = $m['new'][0] ?? $m['old'][0];
            $prefix = $m['pre'][0] ?? '';
            return $esc($prefix) . '<a href="/discuss/' . $esc($id) . '">' . $esc($id) . '</a>';
        }
        if (isset($m['mail'][0])) {
            $link = UrlPolicy::sanitize('mailto:' . $m['mail'][0]);
            return $link === null ? null : UrlPolicy::anchor($link, $esc($m['mail'][0]));
        }
        // url / www
        $link = UrlPolicy::sanitize(isset($m['www'][0]) ? 'http://' . $whole : $whole);
        return $link === null ? null : UrlPolicy::anchor($link, $esc($whole));
    }
}
