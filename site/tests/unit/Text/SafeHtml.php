<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Text;

/**
 * Independent safety checker for renderer output (it shares no code with the renderer).
 * Reports: unknown elements/attributes, event handlers, bad URLs, bad style values,
 * unbalanced or mis-nested tags, stray `<` / `>` / unknown entities in text or attribute values.
 */
trait SafeHtml
{
    private const ELEMENTS = [
        'a' => ['href', 'rel', 'class'], 'b' => [], 'i' => [], 'u' => [], 's' => [], 'br' => [], 'hr' => [],
        'span' => ['class', 'style'], 'blockquote' => [], 'cite' => [], 'pre' => ['class'], 'code' => [],
        'ul' => [], 'ol' => ['type'], 'li' => [], 'img' => ['src', 'alt', 'loading', 'class'],
        'figure' => ['class'], 'figcaption' => [], 'div' => ['class'],
    ];
    private const VOID = ['br', 'hr', 'img'];
    private const BAD_ENTITY = '/&(?!(?:amp|lt|gt|quot|#039);)/';

    private function assertSafeHtml(string $html, string $context = ''): void
    {
        $this->assertSame([], $this->safeHtmlErrors($html), "unsafe or malformed HTML. $context");
    }

    /** @return list<string> */
    private function safeHtmlErrors(string $html): array
    {
        $errors = [];
        $stack = [];
        foreach (preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $t) {
            if ($t[0] !== '<') {
                if (strpbrk($t, '<>') !== false || preg_match(self::BAD_ENTITY, $t) === 1) {
                    $errors[] = "bad text: $t";
                }
                continue;
            }
            if (preg_match('/^<(\/?)([a-z0-9]+)((?:\s+[a-z\-]+="[^"<>]*")*)>$/', $t, $m) !== 1) {
                $errors[] = "malformed tag: $t";
                continue;
            }
            [, $close, $name, $attrs] = $m;
            if (!isset(self::ELEMENTS[$name])) {
                $errors[] = "element <$name> not allowed";
                continue;
            }
            if ($close === '/') {
                if (in_array($name, self::VOID, true) || array_pop($stack) !== $name) {
                    $errors[] = "mis-nested </$name>";
                }
                continue;
            }
            preg_match_all('/\s([a-z\-]+)="([^"]*)"/', $attrs, $am, PREG_SET_ORDER);
            foreach ($am as [, $an, $av]) {
                if (!in_array($an, self::ELEMENTS[$name], true)) {
                    $errors[] = "attribute $an on <$name> not allowed";
                } elseif (preg_match(self::BAD_ENTITY, $av) === 1) {
                    $errors[] = "bad entity in $an";
                } elseif (($why = $this->badAttribute($an, html_entity_decode($av, ENT_QUOTES | ENT_HTML5))) !== null) {
                    $errors[] = "$an=\"$av\": $why";
                }
            }
            if (!in_array($name, self::VOID, true)) {
                $stack[] = $name;
            }
        }
        if ($stack !== []) {
            $errors[] = 'unclosed elements: ' . implode(',', $stack);
        }
        return $errors;
    }

    private function badAttribute(string $attr, string $v): ?string
    {
        $ok = match ($attr) {
            'href' => preg_match('~^(?:https?://[^\s"<>]+|ftp://[^\s"<>]+|mailto:[^\s"<>]+|[/#?][^\s"<>]*|[A-Za-z0-9_.\-][^\s:"<>]*)$~', $v) === 1,
            'src' => preg_match('~^(?:https://[^\s"<>]+|/(?!/)[^\s"<>]*)$~', $v) === 1,
            'style' => preg_match('/^(?:color:(?:#[0-9a-f]{3}|#[0-9a-f]{6}|[a-z]+)|font-size:(?:[5-9][0-9]|1[0-9]{2}|200)%)$/', $v) === 1,
            'rel' => $v === 'nofollow ugc noopener',
            'class' => preg_match('/^[a-z\- ]+$/', $v) === 1,
            'type' => in_array($v, ['a', 'A', 'i', 'I'], true),
            default => true,
        };
        return $ok ? null : 'value not allowed';
    }
}
