<?php
declare(strict_types=1);

namespace Cosmo\Auth;

/** Recognises addresses that are very unlikely to belong to an academic institution (.com, .info, webmail...). */
final class EmailDomain
{
    /** Long (generic) top-level domains that institutions do use; any other one of 3+ letters is treated as non-academic. */
    private const INSTITUTIONAL_TLDS = ['edu', 'gov', 'mil', 'int', 'org', 'cat', 'eus', 'gal', 'cern', 'museum'];
    /** Country domains sold mostly as generic ones. */
    private const GENERIC_CC = ['ai', 'cc', 'co', 'fm', 'io', 'me', 'tv', 'ws'];
    /** Webmail providers with country or .org domains. */
    private const WEBMAIL = ['aol', 'fastmail', 'freenet', 'gmail', 'gmx', 'googlemail', 'hotmail', 'icloud', 'inet', 'laposte', 'libero',
        'live', 'mail', 'o2', 'online', 'orange', 'outlook', 'posteo', 'proton', 'protonmail', 'riseup', 'seznam', 't-online', 'web', 'yahoo', 'yandex'];

    public static function looksNonAcademic(string $email): bool
    {
        $labels = explode('.', strtolower(substr((string) strrchr($email, '@'), 1)));
        $n = count($labels);
        if ($n < 2) {
            return true;
        }
        $tld = $labels[$n - 1];
        if (strlen($tld) > 2 ? !in_array($tld, self::INSTITUTIONAL_TLDS, true) : in_array($tld, self::GENERIC_CC, true)) {
            return true;
        }
        $name = $labels[$n - 2];
        // gmx.de, but not mail.ioffe.ru; and company domains such as x.co.uk, x.com.br
        return in_array($name, self::WEBMAIL, true) || ($n > 2 && strlen($tld) === 2 && in_array($name, ['co', 'com'], true));
    }
}
