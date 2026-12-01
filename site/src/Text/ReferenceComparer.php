<?php
declare(strict_types=1);

namespace Cosmo\Text;

use DOMDocument;
use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Renderer;

/**
 * Helpers for checking our renderer against s9e's own rendering of the legacy phpBB XML
 * (importer `--verify`, and the golden-file tests).
 *
 * phpBB's configured renderer cannot be used standalone, so referenceHtml() builds a minimal s9e
 * renderer that knows the tags found in the stored XML. Its templates are deliberately bare: only
 * the visible *text* is compared, so styling does not matter.
 */
final class ReferenceComparer
{
    private static ?Renderer $renderer = null;

    /** Visible text of an HTML fragment, whitespace-normalised. Block boundaries and <br> count as whitespace. */
    public static function textOf(string $html): string
    {
        // A non-https [img] becomes a plain link to the image; s9e showed no text for any image.
        $html = preg_replace('~<a class="img-link"[^>]*>.*?</a>~s', '', $html) ?? $html;
        $html = preg_replace('~<br\s*/?>~i', ' ', $html) ?? $html;
        $html = preg_replace('~</?(?:blockquote|ul|ol|li|pre|hr|figure|figcaption|div|p|cite)\b[^>]*>~i', ' ', $html) ?? $html;

        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $text = $doc->getElementsByTagName('div')->item(0)?->textContent ?? '';
        return trim(preg_replace('/[\s\x{a0}]+/u', ' ', $text) ?? $text);
    }

    /**
     * Text of s9e's rendering of the stored XML, normalised for comparison with textOf(our HTML):
     * MathJax delimiters we add (and the literal "[tex]" markers phpBB showed) are dropped from both.
     */
    public static function comparable(string $text): string
    {
        $text = str_replace(['\\(', '\\)', '\\[', '\\]', '[tex]', '[/tex]'], '', $text);
        return preg_replace('/\s+/u', '', $text) ?? $text; // whitespace is layout, not content
    }

    /** First point where two comparable texts differ, as a short excerpt; null when equal. */
    public static function firstDifference(string $a, string $b): ?string
    {
        $a = self::comparable($a);
        $b = self::comparable($b);
        if ($a === $b) {
            return null;
        }
        $i = 0;
        $max = min(strlen($a), strlen($b));
        while ($i < $max && $a[$i] === $b[$i]) {
            $i++;
        }
        $from = max(0, $i - 30);
        return sprintf('at byte %d: reference "%s" vs ours "%s"', $i, substr($a, $from, 70), substr($b, $from, 70));
    }

    /** s9e's own HTML for phpBB's stored XML (`<t>`/`<r>`), using bare templates for the tags phpBB defines. */
    public static function referenceHtml(string $xml): string
    {
        return self::renderer()->render($xml);
    }

    private static function renderer(): Renderer
    {
        if (self::$renderer !== null) {
            return self::$renderer;
        }
        $c = new Configurator();
        $c->rendering->setEngine('PHP'); // no ext-xsl needed
        $plain = '<xsl:apply-templates/>';
        $tags = [
            'B' => "<b>$plain</b>", 'I' => "<i>$plain</i>", 'U' => "<u>$plain</u>", 'COLOR' => "<span>$plain</span>",
            'SIZE' => "<span>$plain</span>", 'URL' => "<a>$plain</a>", 'EMAIL' => "<a>$plain</a>",
            'LINK_TEXT' => $plain, 'CODE' => "<pre><code>$plain</code></pre>", 'LIST' => "<ul>$plain</ul>",
            'LI' => "<li>$plain</li>", 'LATEX' => "<span>$plain</span>", 'MATH' => "<span>$plain</span>",
            'ATTACHMENT' => $plain, 'E' => $plain, 'IMG' => '<img/>', 'HR' => '<hr/>',
        ];
        foreach ($tags as $name => $template) {
            $c->tags->add($name)->template = $template;
        }
        $quote = $c->tags->add('QUOTE');
        $quote->attributes->add('author');
        $quote->template = '<blockquote><xsl:if test="@author"><cite><xsl:value-of select="@author"/> wrote:</cite></xsl:if>'
            . $plain . '</blockquote>';

        return self::$renderer = $c->finalize()['renderer'];
    }
}
