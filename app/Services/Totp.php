<?php
namespace App\Services;

class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function secret(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(20)) as $byte) $bits .= str_pad(decbin(ord($byte)),8,'0',STR_PAD_LEFT);
        $out = '';
        foreach (str_split($bits,5) as $chunk) $out .= self::ALPHABET[bindec($chunk)];
        return $out;
    }

    public static function code(string $secret, int $counter): string
    {
        $bits = '';
        foreach (str_split($secret) as $c) {
            $value = strpos(self::ALPHABET,$c);
            if ($value === false) throw new \InvalidArgumentException('Invalid authenticator key.');
            $bits .= str_pad(decbin($value),5,'0',STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits,8) as $chunk) if (strlen($chunk)===8) $key .= chr(bindec($chunk));
        $mac = hash_hmac('sha1',pack('N2',intdiv($counter,4294967296),$counter % 4294967296),$key,true);
        $offset = ord($mac[19]) & 15;
        $n = unpack('N',substr($mac,$offset,4))[1] & 0x7fffffff;
        return str_pad((string)($n%1000000),6,'0',STR_PAD_LEFT);
    }

    public static function match(string $secret, string $code, ?int $last = null, ?int $timestamp = null): ?int
    {
        if (!preg_match('/^\d{6}$/D',$code)) return null;
        $counter = intdiv($timestamp??time(),30);
        for ($i=-1; $i<=1; $i++) {
            $step=$counter+$i;
            if ($step>=0 && ($last===null || $step>$last) && hash_equals(self::code($secret,$step),$code)) return $step;
        }
        return null;
    }
}
