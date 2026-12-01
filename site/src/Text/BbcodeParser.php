<?php
declare(strict_types=1);

namespace Cosmo\Text;

/**
 * Small tokenizer + stack parser: BBCode source -> tree of BbNode / string.
 *
 * Rules (they mirror phpBB's s9e behaviour closely enough for stored posts):
 *  - tag names are case-insensitive; unknown tags and stray closers stay literal text;
 *  - formatting containers left open are closed implicitly at the end / by an outer closer;
 *  - [code], [latex], [math], [tex], [img], [attachment], and [url]/[email] without argument are
 *    "raw": their content is taken verbatim up to the closing tag and never parsed;
 *  - [url=..]/[email=..] containers need a closing tag, otherwise they are literal;
 *  - nesting is capped (MAX_DEPTH overall, MAX_QUOTES quotes); beyond it the tag is literal.
 */
final class BbcodeParser
{
    private const MAX_DEPTH = 40;
    private const MAX_QUOTES = 10;
    private const MAX_REOPEN = 200;
    private const INLINE = ['b', 'i', 'u', 's', 'color', 'size'];

    private const RAW = ['code', 'latex', 'math', 'tex', 'img', 'attachment'];
    private const CONTAINERS = ['b', 'i', 'u', 's', 'color', 'size', 'quote', 'list'];
    private const LINKS = ['url', 'email'];
    /** Block-level: one newline directly after the closing tag is not a visible line break. */
    private const BLOCKS = ['quote', 'list', 'code', 'hr'];

    /** [tag attrs]; attribute part is length-bounded and possessive so scanning is linear. */
    private const TAG = '~\[(/?)([a-z*]{1,10})((?:=|\s+[a-z_][a-z0-9_]*=)(?:"[^"]{0,300}"|\'[^\']{0,300}\'|[^\]"\']){0,600}+)?\]~Ai';

    /** @var list<BbNode> */
    private array $stack = [];
    /** @var array<string,int> openers refused (too deep / nested link): their closers must stay literal too */
    private array $refused = [];
    private int $reopened = 0;
    /** @var array<string,bool> closing tags known not to exist later in the source */
    private array $noClose = [];

    /** @return list<string|BbNode> */
    public function parse(string $src): array
    {
        $root = new BbNode('#root');
        $this->stack = [$root];
        $this->refused = [];
        $this->noClose = [];
        $this->reopened = 0;

        $len = strlen($src);
        $i = 0;
        while ($i < $len) {
            $p = strpos($src, '[', $i);
            if ($p === false) {
                $this->text(substr($src, $i));
                break;
            }
            if ($p > $i) {
                $this->text(substr($src, $i, $p - $i));
            }
            // Cheap pre-check, then the bounded tag regex; a failed match is just a literal '['.
            $next = $src[$p + 1] ?? '';
            if (!(ctype_alpha($next) || $next === '/' || $next === '*') || preg_match(self::TAG, $src, $m, 0, $p) !== 1) {
                $q = strpos($src, '[', $p + 1);
                $i = $q === false ? $len : $q;
                $this->text(substr($src, $p, $i - $p));
                continue;
            }
            $i = $p + strlen($m[0]);
            $closing = $m[1] === '/';
            $name = strtolower($m[2]);
            $argStr = $m[3] ?? '';

            if ($closing) {
                if ($argStr !== '' || !$this->closeTag($name)) {
                    $this->text($m[0]);
                }
            } elseif (in_array($name, self::RAW, true) || (in_array($name, self::LINKS, true) && $argStr === '')) {
                $end = $this->findClose($src, $name, $i);
                $closerLen = strlen($name) + 3;
                if ($end === null && $name === 'code') {
                    // phpBB's parser lets an unclosed [code] run to the end of the post; so do we.
                    $end = $len;
                    $closerLen = 0;
                }
                if ($end === null) {
                    $this->text($m[0]);
                } elseif (in_array($name, self::LINKS, true) && $this->inLink()) {
                    $this->refuse($name); // no links inside links; its closer must stay literal too
                    $this->text($m[0]);
                } else {
                    $this->append(new BbNode($name, self::attrs($argStr), [], substr($src, $i, $end - $i)));
                    $i = $end + $closerLen;
                }
            } elseif ($name === 'hr') {
                $this->append(new BbNode('hr'));
            } elseif ($name === '*') {
                if (!$this->openItem()) {
                    $this->text($m[0]);
                }
            } elseif (in_array($name, self::CONTAINERS, true) || in_array($name, self::LINKS, true)) {
                if (!$this->open($name, $argStr, $src, $i)) {
                    $this->refuse($name);
                    $this->text($m[0]);
                }
            } else {
                $this->text($m[0]); // unknown tag
            }
        }
        return $root->kids;
    }

    private function refuse(string $name): void
    {
        $this->refused[$name] = ($this->refused[$name] ?? 0) + 1;
    }

    private function inLink(): bool
    {
        foreach ($this->stack as $n) {
            if (in_array($n->tag, self::LINKS, true)) {
                return true;
            }
        }
        return false;
    }

    /** Position of the closing tag `[/name]` at or after $from (case-insensitive), or null. */
    private function findClose(string $src, string $name, int $from): ?int
    {
        if (isset($this->noClose[$name])) {
            return null;
        }
        $pos = stripos($src, '[/' . $name . ']', $from);
        if ($pos === false) {
            $this->noClose[$name] = true; // later searches start later, so they fail too
            return null;
        }
        return $pos;
    }

    private function open(string $name, string $argStr, string $src, int $from): bool
    {
        $depth = count($this->stack) - 1;
        if ($depth >= self::MAX_DEPTH) {
            return false;
        }
        if ($name === 'quote' && $this->count('quote') >= self::MAX_QUOTES) {
            return false;
        }
        if ($name === 's' && $this->findClose($src, $name, $from) === null) {
            return false; // phpBB has no [s]; it only counts as strikethrough when properly closed
        }
        if (in_array($name, self::LINKS, true) && (!str_starts_with($argStr, '=') || $this->inLink() || $this->findClose($src, $name, $from) === null)) {
            return false;
        }
        $node = new BbNode($name, self::attrs($argStr, $name === 'quote'));
        $this->append($node);
        $this->stack[] = $node;
        return true;
    }

    /** [*]: starts a list item inside the nearest [list], implicitly ending the previous item. */
    private function openItem(): bool
    {
        for ($k = count($this->stack) - 1; $k > 0; $k--) {
            $tag = $this->stack[$k]->tag;
            if ($tag === '*' || $tag === 'list') {
                // Keep the list on top of the stack: drop an open previous item (and anything
                // left open inside it), or whatever formatting is open directly inside the list.
                array_splice($this->stack, $tag === '*' ? $k : $k + 1);
                $item = new BbNode('*');
                $this->append($item);
                $this->stack[] = $item;
                return true;
            }
        }
        return false;
    }

    /** Handle `[/name]`; false if there is nothing to close (the tag is then literal text). */
    private function closeTag(string $name): bool
    {
        if ($name === 'hr') {
            return true; // [hr][/hr] is how phpBB stores it; the closer carries no meaning
        }
        if (!in_array($name, self::CONTAINERS, true) && !in_array($name, self::LINKS, true) && $name !== '*') {
            return false;
        }
        if (($this->refused[$name] ?? 0) > 0) {
            $this->refused[$name]--;
            return false;
        }
        for ($k = count($this->stack) - 1; $k > 0; $k--) {
            if ($this->stack[$k]->tag === $name) {
                // Closes it and everything opened after it. Inline formatting that was open
                // inside ([b][i]x[/b]y[/i]) is re-opened afterwards, as HTML parsers and s9e do.
                $reopen = array_filter(
                    array_slice($this->stack, $k + 1),
                    static fn(BbNode $n): bool => in_array($n->tag, self::INLINE, true)
                );
                array_splice($this->stack, $k);
                foreach ($reopen as $n) {
                    if ($this->reopened++ < self::MAX_REOPEN) {
                        $copy = new BbNode($n->tag, $n->attrs);
                        $this->append($copy);
                        $this->stack[] = $copy;
                    }
                }
                return true;
            }
        }
        return false;
    }

    private function count(string $tag): int
    {
        $c = 0;
        foreach ($this->stack as $n) {
            $c += $n->tag === $tag ? 1 : 0;
        }
        return $c;
    }

    private function append(BbNode $node): void
    {
        $this->stack[count($this->stack) - 1]->kids[] = $node;
    }

    private function text(string $t): void
    {
        $top = $this->stack[count($this->stack) - 1];
        $n = count($top->kids);
        $last = $n > 0 ? $top->kids[$n - 1] : null;
        if ($last instanceof BbNode && $t !== '' && $t[0] === "\n" && in_array($last->tag, self::BLOCKS, true)) {
            $t = substr($t, 1); // block elements already end the line
        }
        if ($t === '') {
            return;
        }
        if (is_string($last)) {
            $top->kids[$n - 1] = $last . $t;
        } else {
            $top->kids[] = $t;
        }
    }

    /**
     * Parse the part of a tag after its name: `=value`, `="quoted value" name=value ...`.
     * @return array<string,string> '' is the default attribute.
     */
    public static function attrs(string $s, bool $quote = false): array
    {
        $out = [];
        $rest = $s;
        if (str_starts_with($s, '=')) {
            preg_match('~^=(?:"([^"]*)"|\'([^\']*)\'|(\S*))~', $s, $m, PREG_UNMATCHED_AS_NULL);
            $out[''] = $m[1] ?? $m[2] ?? $m[3] ?? '';
            $rest = substr($s, strlen($m[0]));
            // Old style [quote=John Smith]: an unquoted author may contain spaces.
            if ($quote && ($m[3] ?? '') !== '' && trim($rest) !== '' && preg_match('/^\s*\w+=/', $rest) !== 1) {
                $out[''] = trim($m[3] . $rest);
                $rest = '';
            }
        }
        if ($rest !== '' && preg_match_all('~\s([a-z_][a-z0-9_]*)=(?:"([^"]*)"|\'([^\']*)\'|(\S*))~i', $rest, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
            foreach ($all as $a) {
                $out[strtolower($a[1])] = $a[2] ?? $a[3] ?? $a[4] ?? '';
            }
        }
        return $out;
    }
}
