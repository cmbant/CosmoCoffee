<?php
declare(strict_types=1);

namespace Cosmo\Text;

/**
 * BBCode source -> safe HTML. This class is the ONLY producer of HTML for post bodies.
 *
 * Safety model: the parser yields a tree of known tags; every string is escaped on output; every
 * attribute value is either escaped, or validated against a fixed whitelist (colours, sizes, list
 * types) or UrlPolicy. There is no code path that copies user text into markup unescaped.
 */
final class BbcodeRenderer
{
    private const COLOR_NAMES = [
        'aliceblue', 'antiquewhite', 'aqua', 'aquamarine', 'azure', 'beige', 'bisque', 'black', 'blanchedalmond',
        'blue', 'blueviolet', 'brown', 'burlywood', 'cadetblue', 'chartreuse', 'chocolate', 'coral',
        'cornflowerblue', 'cornsilk', 'crimson', 'cyan', 'darkblue', 'darkcyan', 'darkgoldenrod', 'darkgray',
        'darkgreen', 'darkgrey', 'darkkhaki', 'darkmagenta', 'darkolivegreen', 'darkorange', 'darkorchid',
        'darkred', 'darksalmon', 'darkseagreen', 'darkslateblue', 'darkslategray', 'darkslategrey',
        'darkturquoise', 'darkviolet', 'deeppink', 'deepskyblue', 'dimgray', 'dimgrey', 'dodgerblue',
        'firebrick', 'floralwhite', 'forestgreen', 'fuchsia', 'gainsboro', 'ghostwhite', 'gold', 'goldenrod',
        'gray', 'green', 'greenyellow', 'grey', 'honeydew', 'hotpink', 'indianred', 'indigo', 'ivory', 'khaki',
        'lavender', 'lavenderblush', 'lawngreen', 'lemonchiffon', 'lightblue', 'lightcoral', 'lightcyan',
        'lightgoldenrodyellow', 'lightgray', 'lightgreen', 'lightgrey', 'lightpink', 'lightsalmon',
        'lightseagreen', 'lightskyblue', 'lightslategray', 'lightslategrey', 'lightsteelblue', 'lightyellow',
        'lime', 'limegreen', 'linen', 'magenta', 'maroon', 'mediumaquamarine', 'mediumblue', 'mediumorchid',
        'mediumpurple', 'mediumseagreen', 'mediumslateblue', 'mediumspringgreen', 'mediumturquoise',
        'mediumvioletred', 'midnightblue', 'mintcream', 'mistyrose', 'moccasin', 'navajowhite', 'navy',
        'oldlace', 'olive', 'olivedrab', 'orange', 'orangered', 'orchid', 'palegoldenrod', 'palegreen',
        'paleturquoise', 'palevioletred', 'papayawhip', 'peachpuff', 'peru', 'pink', 'plum', 'powderblue',
        'purple', 'rebeccapurple', 'red', 'rosybrown', 'royalblue', 'saddlebrown', 'salmon', 'sandybrown',
        'seagreen', 'seashell', 'sienna', 'silver', 'skyblue', 'slateblue', 'slategray', 'slategrey', 'snow',
        'springgreen', 'steelblue', 'tan', 'teal', 'thistle', 'tomato', 'turquoise', 'violet', 'wheat', 'white',
        'whitesmoke', 'yellow', 'yellowgreen',
    ];

    private const IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/jpg', 'image/pjpeg', 'image/gif', 'image/webp'];
    private const OL_TYPES = ['a' => 'a', 'A' => 'A', 'i' => 'i', 'I' => 'I'];
    /** Raw/looser inputs this big are cut: the renderer is meant for forum posts, not books. */
    private const MAX_INPUT = 1_000_000;

    /** @var array<int, array<string,mixed>> */
    private array $attachments = [];
    /** @var array<int,bool> attachment ids rendered inline during the current render() */
    private array $placed = [];

    /**
     * @param string $bbcode source text (UTF-8)
     * @param list<array{id:int,filename:string,mimetype:string,filesize:int,comment:string}> $attachments
     *        the post's attachments. phpBB's `[attachment=N]` is an index into the post's attachment
     *        list ordered by attach_id DESC (viewtopic.php: ORDER BY attach_id DESC; the s9e XML
     *        stores that index; see parse_attachments() in includes/functions_content.php). We sort
     *        here so callers may pass them in any order.
     * @param array<int,int>|null $placedIds receives the ids of attachments rendered inline
     */
    public function render(string $bbcode, array $attachments = [], ?array &$placedIds = null): string
    {
        usort($attachments, static fn(array $a, array $b): int => (int)$b['id'] <=> (int)$a['id']);
        $this->attachments = array_values($attachments);
        $this->placed = [];

        $src = mb_scrub(substr($bbcode, 0, self::MAX_INPUT), 'UTF-8');
        $src = str_replace(["\r\n", "\r"], "\n", $src);
        $src = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $src) ?? '';

        $html = $this->kids((new BbcodeParser())->parse($src), false);
        $placedIds = array_keys($this->placed);
        return $html;
    }

    /** Body plus any attachments that were not placed inline, as shown under a post. */
    public function renderPost(string $bbcode, array $attachments = []): string
    {
        $html = $this->render($bbcode, $attachments, $placed);
        return $html . $this->renderUnplacedAttachments($attachments, $placed);
    }

    /**
     * @param list<array<string,mixed>> $attachments
     * @param array<int,int> $placedIds
     */
    public function renderUnplacedAttachments(array $attachments, array $placedIds): string
    {
        usort($attachments, static fn(array $a, array $b): int => (int)$b['id'] <=> (int)$a['id']);
        $out = '';
        foreach ($attachments as $a) {
            if (!in_array((int)$a['id'], array_map('intval', $placedIds), true)) {
                $out .= $this->attachment($a);
            }
        }
        return $out === '' ? '' : '<div class="attachments">' . $out . '</div>';
    }

    /**
     * Anonymous viewers never see addresses: replace email links (and their text) by a notice.
     * Relies on every email link being emitted as `<a class="email" href="mailto:...">...</a>`.
     */
    public static function hideEmails(string $html): string
    {
        return preg_replace(
            '~<a class="email" href="mailto:[^"]*">.*?</a>~s',
            '<span class="email-hidden">[log in to view email]</span>',
            $html
        ) ?? $html;
    }

    // ------------------------------------------------------------------ tree rendering

    /** @param list<string|BbNode> $kids */
    private function kids(array $kids, bool $inLink): string
    {
        $html = '';
        foreach ($kids as $k) {
            $html .= is_string($k) ? $this->text($k, $inLink) : $this->node($k, $inLink);
        }
        return $html;
    }

    private function text(string $t, bool $inLink): string
    {
        $html = $inLink ? UrlPolicy::esc($t) : Autolinker::link($t);
        return str_replace("\n", '<br>', $html);
    }

    private function node(BbNode $n, bool $inLink): string
    {
        return match ($n->tag) {
            'b', 'i', 'u', 's' => "<{$n->tag}>" . $this->kids($n->kids, $inLink) . "</{$n->tag}>",
            'color' => $this->styled($n, $this->color($n->attr()), 'color:', $inLink),
            'size' => $this->styled($n, $this->size($n->attr()), 'font-size:', $inLink),
            'quote' => $this->quote($n, $inLink),
            'list' => $this->list($n, $inLink),
            '*' => '<li>' . self::trimBr($this->kids($n->kids, $inLink)) . '</li>',
            'hr' => '<hr>',
            'code' => '<pre class="code"><code>' . UrlPolicy::esc(self::trimOneNewline($n->text)) . '</code></pre>',
            'latex', 'math', 'tex' => $this->math($n->text),
            'img' => $this->img($n->text),
            'attachment' => $this->inlineAttachment($n),
            'url' => $this->url($n, $inLink),
            'email' => $this->email($n, $inLink),
            default => $this->kids($n->kids, $inLink),
        };
    }

    private function styled(BbNode $n, ?string $value, string $prop, bool $inLink): string
    {
        $inner = $this->kids($n->kids, $inLink);
        return $value === null ? $inner : '<span style="' . $prop . $value . '">' . $inner . '</span>';
    }

    /** #rgb, #rrggbb or a CSS named colour; anything else is not styled. */
    private function color(string $v): ?string
    {
        $v = strtolower(trim($v));
        if (preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/', $v) === 1) {
            return $v;
        }
        return in_array($v, self::COLOR_NAMES, true) ? $v : null;
    }

    /** phpBB sizes are percentages, clamped to 50..200. */
    private function size(string $v): ?string
    {
        if (preg_match('/^\s*([0-9]{1,6})\s*$/', $v, $m) !== 1) {
            return null;
        }
        return max(50, min(200, (int)$m[1])) . '%';
    }

    private function quote(BbNode $n, bool $inLink): string
    {
        $kids = $n->kids;
        // The newline right after [quote] / right before [/quote] is layout, not content.
        if (is_string($kids[0] ?? null) && str_starts_with($kids[0], "\n")) {
            $kids[0] = substr($kids[0], 1);
        }
        $last = count($kids) - 1;
        if ($last >= 0 && is_string($kids[$last]) && str_ends_with($kids[$last], "\n")) {
            $kids[$last] = substr($kids[$last], 0, -1);
        }
        $author = trim($n->attr() !== '' ? $n->attr() : $n->attr('author'));
        $cite = $author === '' ? '' : '<cite>' . UrlPolicy::esc($author) . ' wrote:</cite>';
        return '<blockquote>' . $cite . $this->kids($kids, $inLink) . '</blockquote>';
    }

    private function list(BbNode $n, bool $inLink): string
    {
        $type = $n->attr();
        $tag = $type === '' || !in_array($type, ['1', 'a', 'A', 'i', 'I'], true) ? 'ul' : 'ol';
        $attr = isset(self::OL_TYPES[$type]) ? ' type="' . self::OL_TYPES[$type] . '"' : '';

        // Content outside any [*] (usually just the newline after [list]) goes into an
        // implicit item, but only when it is not blank.
        $html = '';
        $loose = [];
        $flush = function () use (&$html, &$loose, $inLink): void {
            $inner = self::trimBr($this->kids($loose, $inLink));
            $loose = [];
            if ($inner !== '') {
                $html .= '<li>' . $inner . '</li>';
            }
        };
        foreach ($n->kids as $k) {
            if ($k instanceof BbNode && $k->tag === '*') {
                $flush();
                $html .= $this->node($k, $inLink);
            } else {
                $loose[] = $k;
            }
        }
        $flush();
        return "<$tag$attr>$html</$tag>";
    }

    private function url(BbNode $n, bool $inLink): string
    {
        if ($n->attrs === [] || !array_key_exists('', $n->attrs)) {
            // [url]address[/url]
            $address = trim($n->text);
            $link = UrlPolicy::sanitize($address);
            return $link === null ? UrlPolicy::esc($n->text) : UrlPolicy::anchor($link, UrlPolicy::esc($address));
        }
        // [url=address]formatted text[/url]
        $link = UrlPolicy::sanitize($n->attr());
        if ($link === null) {
            return $this->kids($n->kids, $inLink);
        }
        return UrlPolicy::anchor($link, $this->kids($n->kids, true));
    }

    private function email(BbNode $n, bool $inLink): string
    {
        $raw = array_key_exists('', $n->attrs);
        $address = trim($raw ? $n->attr() : $n->text);
        $link = self::validEmail($address) ? UrlPolicy::sanitize('mailto:' . $address) : null;
        if ($link === null) {
            return $raw ? $this->kids($n->kids, $inLink) : UrlPolicy::esc($n->text);
        }
        return UrlPolicy::anchor($link, $raw ? $this->kids($n->kids, true) : UrlPolicy::esc($address));
    }

    private static function validEmail(string $a): bool
    {
        return preg_match('/^[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+$/', $a) === 1;
    }

    /** https or relative images only; http images become links (no mixed content). */
    private function img(string $content): string
    {
        $address = trim($content);
        // Seen in real posts: [img][attachment=0]name.png[/attachment][/img]
        if (preg_match('~^\[attachment=(\d{1,6})\](.*)\[/attachment\]$~is', $address, $m) === 1) {
            return $this->inlineAttachment(new BbNode('attachment', ['' => $m[1]], [], $m[2]));
        }
        $link = UrlPolicy::sanitize($address);
        if ($link === null || $link['kind'] === UrlPolicy::KIND_MAIL || $link['scheme'] === 'ftp'
            || ($link['kind'] === UrlPolicy::KIND_SELF && !str_starts_with($link['url'], '/'))) {
            return UrlPolicy::esc($content); // images must be https:// or site-absolute /paths
        }
        if ($link['kind'] === UrlPolicy::KIND_EXTERNAL && $link['scheme'] !== 'https') {
            return str_replace('<a ', '<a class="img-link" ', UrlPolicy::anchor($link, UrlPolicy::esc($address)));
        }
        return '<img src="' . UrlPolicy::esc($link['url']) . '" alt="" loading="lazy" class="post-img">';
    }

    /** [latex]/[math]/[tex] -> MathJax delimiters around escaped TeX (typeset client-side). */
    private function math(string $tex): string
    {
        $display = str_contains($tex, "\n") || str_starts_with(ltrim($tex), '\\begin');
        $tex = trim($tex);
        if ($tex === '') {
            return '';
        }
        return $display
            ? '<span class="math math-display">\\[' . UrlPolicy::esc($tex) . '\\]</span>'
            : '<span class="math">\\(' . UrlPolicy::esc($tex) . '\\)</span>';
    }

    // ------------------------------------------------------------------ attachments

    /**
     * [attachment=N]filename[/attachment]. phpBB's N is the position in the attach_id-DESC list, but
     * that list shrinks when an attachment is deleted later, so in the stored posts N is sometimes
     * stale (9 of 37 tags). The filename inside the tag is the reliable key: use the entry at N when
     * its filename agrees, otherwise the attachment with that filename; if neither exists the
     * attachment is gone and just the filename is shown. A tag without a filename falls back to N.
     */
    private function inlineAttachment(BbNode $n): string
    {
        $decode = static fn(string $s): string => html_entity_decode(trim($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $name = $decode($n->text);
        $idx = $n->attr();
        $att = ctype_digit($idx) ? ($this->attachments[(int)$idx] ?? null) : null;
        if ($name !== '' && ($att === null || $decode((string)$att['filename']) !== $name)) {
            $att = null;
            foreach ($this->attachments as $candidate) {
                if ($decode((string)$candidate['filename']) === $name) {
                    $att = $candidate;
                    break;
                }
            }
        }
        if ($att === null) {
            return UrlPolicy::esc($n->text);
        }
        $this->placed[(int)$att['id']] = true;
        return $this->attachment($att);
    }

    /** @param array<string,mixed> $a */
    private function attachment(array $a): string
    {
        $id = (int)$a['id'];
        $name = UrlPolicy::esc((string)$a['filename']);
        $url = '/download/file.php?id=' . $id;
        if (in_array(strtolower((string)($a['mimetype'] ?? '')), self::IMAGE_MIMES, true)) {
            $comment = trim((string)($a['comment'] ?? ''));
            return '<figure class="attachment"><a href="' . $url . '"><img src="' . $url . '" alt="' . $name
                . '" loading="lazy"></a>' . ($comment === '' ? '' : '<figcaption>' . UrlPolicy::esc($comment) . '</figcaption>')
                . '</figure>';
        }
        return '<a class="attachment" href="' . $url . '">' . $name . '</a> (' . self::formatBytes((int)($a['filesize'] ?? 0)) . ')';
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' bytes';
        }
        return $bytes < 1048576 ? round($bytes / 1024, 1) . ' KiB' : round($bytes / 1048576, 1) . ' MiB';
    }

    // ------------------------------------------------------------------ helpers

    /** Drop one leading and one trailing newline (the ones adjacent to [code] / [/code]). */
    private static function trimOneNewline(string $s): string
    {
        if (str_starts_with($s, "\n")) {
            $s = substr($s, 1);
        }
        return str_ends_with($s, "\n") ? substr($s, 0, -1) : $s;
    }

    /** Trim whitespace and <br> from both ends of rendered HTML (linear time). */
    private static function trimBr(string $h): string
    {
        $start = 0;
        $end = strlen($h);
        while (true) {
            if ($start < $end && ctype_space($h[$start])) {
                $start++;
            } elseif (substr_compare($h, '<br>', $start, 4) === 0 && $start + 4 <= $end) {
                $start += 4;
            } elseif ($end > $start && ctype_space($h[$end - 1])) {
                $end--;
            } elseif ($end - 4 >= $start && substr_compare($h, '<br>', $end - 4, 4) === 0) {
                $end -= 4;
            } else {
                break;
            }
        }
        return substr($h, $start, $end - $start);
    }
}
