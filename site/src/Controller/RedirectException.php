<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Http\HttpException;

/** Thrown to abort with a redirect (e.g. to the login page). */
final class RedirectException extends HttpException
{
    public function __construct(public readonly string $url, int $status = 302)
    {
        parent::__construct($status, 'Redirect', ['Location' => $url]);
    }
}
