<?php
declare(strict_types=1);

namespace Cosmo\Http;

/** Thrown by controllers to produce an error page (404, 403, 410, 429...). */
class HttpException extends \RuntimeException
{
    /** @param array<string,string> $headers */
    public function __construct(public readonly int $status, string $message = '', public readonly array $headers = [])
    {
        parent::__construct($message !== '' ? $message : self::defaultMessage($status), $status);
    }

    public static function defaultMessage(int $status): string
    {
        return match ($status) {
            400 => 'Bad request',
            403 => 'You do not have permission to do that.',
            404 => 'Page not found',
            405 => 'Method not allowed',
            410 => 'This page no longer exists.',
            429 => 'Too many requests. Please wait a little and try again.',
            default => 'Error',
        };
    }

    public static function notFound(string $m = ''): self
    {
        return new self(404, $m);
    }
}
