<?php
declare(strict_types=1);

namespace Cosmo\Text;

use s9e\TextFormatter\Unparser;

/**
 * Converts the post text stored by legacy phpBB 3.2+/3.3 (s9e TextFormatter XML) back to BBCode.
 */
final class LegacyConverter
{
    /**
     * @param string $xml `<t>..</t>` (plain), `<r>..</r>` (rich) or, defensively, anything else.
     * @return string the BBCode the author originally typed (smilies come back as their text).
     */
    public static function toBbcode(string $xml): string
    {
        // phpBB's own generate_text_for_edit() does exactly this: Unparser::unparse().
        if (preg_match('~^\s*<[tr](?:\s[^>]*)?(?:/>|>)~', $xml) === 1) {
            return Unparser::unparse($xml);
        }

        // Not s9e XML (e.g. a phpBB 2 era post that was never converted). Those were stored
        // HTML-escaped, so undo the five basic entities when any are present; otherwise leave alone.
        if (preg_match('/&(?:amp|lt|gt|quot|#0?39);/', $xml) === 1) {
            return htmlspecialchars_decode($xml, ENT_QUOTES | ENT_HTML5);
        }
        return $xml;
    }
}
