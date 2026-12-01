<?php
declare(strict_types=1);

namespace Cosmo\Security;

/**
 * Real client IP: trust CF-Connecting-IP only when REMOTE_ADDR is a Cloudflare edge address.
 */
final class ClientIp
{
    /** @param list<string> $trustedRanges CIDRs (Cloudflare published ranges) */
    public function __construct(private array $trustedRanges) {}

    public function resolve(string $remoteAddr, string $cfConnectingIp): string
    {
        if ($cfConnectingIp !== '' && filter_var($cfConnectingIp, FILTER_VALIDATE_IP) && $this->isTrusted($remoteAddr)) {
            return $cfConnectingIp;
        }
        return $remoteAddr;
    }

    public function isTrusted(string $ip): bool
    {
        foreach ($this->trustedRanges as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return true;
            }
        }
        return false;
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = array_pad(explode('/', trim($cidr), 2), 2, null);
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton((string) $net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $bits = $bits === null ? strlen($ipBin) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = (0xff << (8 - $rem)) & 0xff;
        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }

    /** Load ranges from a file (one CIDR per line), falling back to the built-in list. */
    public static function loadRanges(?string $file): array
    {
        if ($file !== null && is_file($file)) {
            $lines = array_filter(array_map('trim', file($file) ?: []), static fn ($l) => $l !== '' && $l[0] !== '#');
            if ($lines) {
                return array_values($lines);
            }
        }
        return self::CLOUDFLARE_DEFAULT;
    }

    /** https://www.cloudflare.com/ips-v4 and ips-v6 (refreshed by bin/daily_cron.php into var/cloudflare_ips.txt). */
    public const CLOUDFLARE_DEFAULT = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];
}
