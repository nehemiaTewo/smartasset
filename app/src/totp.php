<?php
// Time-based one-time passwords (RFC 6238), the standard used by Microsoft
// Authenticator, Google Authenticator, Authy, etc.: 6 digits, 30-second steps, SHA-1.

const TOTP_PERIOD = 30;
const TOTP_DIGITS = 6;
const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function totp_new_secret(): string
{
    $bytes = random_bytes(20);                       // 160-bit secret
    $bits = '';
    foreach (str_split($bytes) as $b) $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= BASE32[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}

function base32_decode_secret(string $secret): string
{
    $bits = '';
    foreach (str_split(strtoupper($secret)) as $c) {
        $i = strpos(BASE32, $c);
        if ($i === false) continue;
        $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) $out .= chr(bindec($byte));
    }
    return $out;
}

function totp_code(string $secret, int $step): string
{
    $hash = hash_hmac('sha1', pack('J', $step), base32_decode_secret($secret), true);
    $offset = ord($hash[19]) & 0x0f;
    $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16)
           | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
    return str_pad((string) ($value % 10 ** TOTP_DIGITS), TOTP_DIGITS, '0', STR_PAD_LEFT);
}

// Accepts the current code or one step either side (phone clocks drift a little).
// Returns the matching time step, so the caller can refuse to accept it twice.
function totp_match(string $secret, string $code, ?int $lastStep): ?int
{
    if (!preg_match('/^\d{6}$/', $code)) return null;
    $now = intdiv(time(), TOTP_PERIOD);
    foreach ([0, -1, 1] as $d) {
        $step = $now + $d;
        if ($lastStep !== null && $step <= $lastStep) continue;   // no replaying an old code
        if (hash_equals(totp_code($secret, $step), $code)) return $step;
    }
    return null;
}

function totp_uri(string $secret, string $email): string
{
    return 'otpauth://totp/' . rawurlencode('Smart Assets:' . $email)
         . '?secret=' . $secret . '&issuer=' . rawurlencode('Smart Assets')
         . '&algorithm=SHA1&digits=' . TOTP_DIGITS . '&period=' . TOTP_PERIOD;
}