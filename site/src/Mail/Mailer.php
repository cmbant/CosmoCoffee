<?php
declare(strict_types=1);

namespace Cosmo\Mail;

interface Mailer
{
    /** Send a plain-text email. Throws on failure. */
    public function send(string $to, string $subject, string $body, ?string $toName = null): void;
}
