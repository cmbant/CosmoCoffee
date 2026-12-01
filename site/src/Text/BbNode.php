<?php
declare(strict_types=1);

namespace Cosmo\Text;

/**
 * A node of the parsed BBCode tree. Children are either plain strings (unescaped source text)
 * or further BbNode instances. Raw tags ([code], [latex], ...) carry their verbatim content in $text.
 */
final class BbNode
{
    /** @param array<int, string|BbNode> $kids */
    public function __construct(
        public readonly string $tag,
        /** @var array<string,string> attributes; '' is the default attribute ([tag=value]) */
        public readonly array $attrs = [],
        public array $kids = [],
        public readonly string $text = '',
    ) {
    }

    public function attr(string $name = ''): string
    {
        return $this->attrs[$name] ?? '';
    }
}
