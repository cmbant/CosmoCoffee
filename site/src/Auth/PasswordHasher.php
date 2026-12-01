<?php
declare(strict_types=1);

namespace Cosmo\Auth;

/**
 * Password verification for imported phpBB hashes plus new PHP password_hash() hashes.
 *
 * Supported: $2y$ (bcrypt), $argon2id$/$argon2i$ (native), $H$/$P$ (phpass), the phpBB "combined"
 * format $H\2y$... (phpass wrapped in bcrypt, used for ~2.6k accounts converted from phpBB2/3.0) and
 * $CP$ (phpBB converted-password prefix; checked as phpass). Anything else or empty -> false, never an error.
 */
final class PasswordHasher
{
    private const ITOA64 = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public function verify(string $password, string $hash): bool
    {
        if ($hash === '' || strlen($password) > 4096) {
            return false;
        }
        try {
            if (str_starts_with($hash, '$2y$') || str_starts_with($hash, '$2a$') || str_starts_with($hash, '$argon2')) {
                return password_verify($password, $hash);
            }
            if (str_starts_with($hash, '$H\\2y$') || str_starts_with($hash, '$H\\2a$')) {
                // phpBB2-converted accounts may hold phpass(md5(password)) (see phpBB's check_combined_hash).
                return $this->checkCombined($password, $hash) || $this->checkCombined(md5($password), $hash);
            }
            if (str_starts_with($hash, '$CP$')) {
                $hash = substr($hash, 4);
            }
            if (str_starts_with($hash, '$H$') || str_starts_with($hash, '$P$')) {
                return $this->checkPhpass($password, $hash) || $this->checkPhpass(md5($password), $hash);
            }
        } catch (\Throwable) {
            return false;
        }
        return false;
    }

    /** True if the stored hash should be replaced by a fresh password_hash() after a successful login. */
    public function needsRehash(string $hash): bool
    {
        if (!(str_starts_with($hash, '$2y$') || str_starts_with($hash, '$argon2'))) {
            return true;
        }
        return password_needs_rehash($hash, PASSWORD_DEFAULT);
    }

    private function checkPhpass(string $password, string $hash): bool
    {
        $computed = $this->phpass($password, $hash);
        return $computed !== '' && hash_equals($hash, $computed);
    }

    /**
     * Combined hash: '$H\2y$' . <phpass settings: 1 count char + 8 salt> . '$' . <bcrypt cost> . '\' . <22 salt> . '$' . <31 hash>
     * = bcrypt(phpass_hash_part(password)).
     */
    private function checkCombined(string $password, string $hash): bool
    {
        if (!preg_match('#^\$H\\\\(2[ay])\$([./0-9A-Za-z]{9})\$(\d\d)\\\\([./0-9A-Za-z]{22})\$([./0-9A-Za-z]{31})$#D', $hash, $m)) {
            return false;
        }
        [, $bcryptType, $phpassSettings, $cost, $bSalt, $bHash] = $m;
        $phpassSetting = '$H$' . $phpassSettings;
        $p1 = $this->phpass($password, $phpassSetting);
        if ($p1 === '') {
            return false;
        }
        $inner = substr($p1, 12); // 22-char hash part, phpBB strips the settings
        $bSetting = '$' . $bcryptType . '$' . $cost . '$' . $bSalt;
        $full = crypt($inner, $bSetting);
        if (strlen($full) !== 60) {
            return false;
        }
        return hash_equals($bHash, substr($full, 29));
    }

    /** Portable PHP password hashing (phpass), as used by phpBB 3.0 ($H$). Returns '' on bad settings. */
    private function phpass(string $password, string $setting): string
    {
        if (strlen($setting) < 12) {
            return '';
        }
        $countLog2 = strpos(self::ITOA64, $setting[3]);
        if ($countLog2 === false || $countLog2 < 7 || $countLog2 > 30) {
            return '';
        }
        $count = 1 << $countLog2;
        $salt = substr($setting, 4, 8);
        if (strlen($salt) !== 8) {
            return '';
        }
        $hash = md5($salt . $password, true);
        do {
            $hash = md5($hash . $password, true);
        } while (--$count);
        return substr($setting, 0, 12) . $this->encode64($hash, 16);
    }

    private function encode64(string $input, int $count): string
    {
        $output = '';
        $i = 0;
        do {
            $value = ord($input[$i++]);
            $output .= self::ITOA64[$value & 0x3f];
            if ($i < $count) {
                $value |= ord($input[$i]) << 8;
            }
            $output .= self::ITOA64[($value >> 6) & 0x3f];
            if ($i++ >= $count) {
                break;
            }
            if ($i < $count) {
                $value |= ord($input[$i]) << 16;
            }
            $output .= self::ITOA64[($value >> 12) & 0x3f];
            if ($i++ >= $count) {
                break;
            }
            $output .= self::ITOA64[($value >> 18) & 0x3f];
        } while ($i < $count);
        return $output;
    }
}
