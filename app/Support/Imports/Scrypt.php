<?php

namespace App\Support\Imports;

/**
 * scrypt (RFC 7914) in plain PHP, for files other tools encrypt with it,
 * like Dokploy's project exports. libsodium's scrypt picks its own N, r and
 * p and wants a 32-byte salt, so it can't open them. N=32768, r=8 takes a
 * few seconds and about 40 MB: run it in a queued job, not a request.
 */
final class Scrypt
{
    public static function derive(string $password, string $salt, int $n, int $r, int $p, int $length): string
    {
        if ($n < 2 || ($n & ($n - 1)) !== 0 || $r < 1 || $p < 1 || $n * $r > 1 << 20 || $length < 1) {
            throw new \InvalidArgumentException('Unsupported scrypt parameters.');
        }
        $blocks = hash_pbkdf2('sha256', $password, $salt, 1, $p * 128 * $r, true);
        $mixed = '';
        for ($i = 0; $i < $p; $i++) {
            $mixed .= self::romix(substr($blocks, $i * 128 * $r, 128 * $r), $n, $r);
        }

        return hash_pbkdf2('sha256', $password, $mixed, 1, $length, true);
    }

    private static function romix(string $block, int $n, int $r): string
    {
        /** @var list<int> $x */
        $x = array_values((array) unpack('V*', $block));
        $words = 32 * $r;
        // Kept packed: an array of int arrays would take ten times the memory.
        $v = [];
        for ($i = 0; $i < $n; $i++) {
            $v[$i] = pack('V*', ...$x);
            $x = self::blockMix($x, $r);
        }
        for ($i = 0; $i < $n; $i++) {
            /** @var array<int, int> $vj */
            $vj = (array) unpack('V*', $v[$x[16 * (2 * $r - 1)] & ($n - 1)]);
            for ($q = 0; $q < $words; $q++) {
                $x[$q] ^= $vj[$q + 1];
            }
            $x = self::blockMix($x, $r);
        }

        return pack('V*', ...$x);
    }

    /**
     * @param  array<int, int>  $b
     * @return list<int>
     */
    private static function blockMix(array $b, int $r): array
    {
        $x = array_slice($b, (2 * $r - 1) * 16, 16);
        $even = [];
        $odd = [];
        for ($i = 0; $i < 2 * $r; $i++) {
            for ($q = 0; $q < 16; $q++) {
                $x[$q] ^= $b[$i * 16 + $q];
            }
            $x = self::salsa($x);
            if ($i % 2 === 0) {
                array_push($even, ...$x);
            } else {
                array_push($odd, ...$x);
            }
        }

        return [...$even, ...$odd];
    }

    /**
     * Salsa20/8's core on sixteen 32-bit words.
     *
     * @param  array<int, int>  $in
     * @return list<int>
     */
    private static function salsa(array $in): array
    {
        [$x0, $x1, $x2, $x3, $x4, $x5, $x6, $x7, $x8, $x9, $x10, $x11, $x12, $x13, $x14, $x15] = $in;
        for ($i = 0; $i < 4; $i++) {
            $t = ($x0 + $x12) & 0xFFFFFFFF;
            $x4 ^= (($t << 7) | ($t >> 25)) & 0xFFFFFFFF;
            $t = ($x4 + $x0) & 0xFFFFFFFF;
            $x8 ^= (($t << 9) | ($t >> 23)) & 0xFFFFFFFF;
            $t = ($x8 + $x4) & 0xFFFFFFFF;
            $x12 ^= (($t << 13) | ($t >> 19)) & 0xFFFFFFFF;
            $t = ($x12 + $x8) & 0xFFFFFFFF;
            $x0 ^= (($t << 18) | ($t >> 14)) & 0xFFFFFFFF;
            $t = ($x5 + $x1) & 0xFFFFFFFF;
            $x9 ^= (($t << 7) | ($t >> 25)) & 0xFFFFFFFF;
            $t = ($x9 + $x5) & 0xFFFFFFFF;
            $x13 ^= (($t << 9) | ($t >> 23)) & 0xFFFFFFFF;
            $t = ($x13 + $x9) & 0xFFFFFFFF;
            $x1 ^= (($t << 13) | ($t >> 19)) & 0xFFFFFFFF;
            $t = ($x1 + $x13) & 0xFFFFFFFF;
            $x5 ^= (($t << 18) | ($t >> 14)) & 0xFFFFFFFF;
            $t = ($x10 + $x6) & 0xFFFFFFFF;
            $x14 ^= (($t << 7) | ($t >> 25)) & 0xFFFFFFFF;
            $t = ($x14 + $x10) & 0xFFFFFFFF;
            $x2 ^= (($t << 9) | ($t >> 23)) & 0xFFFFFFFF;
            $t = ($x2 + $x14) & 0xFFFFFFFF;
            $x6 ^= (($t << 13) | ($t >> 19)) & 0xFFFFFFFF;
            $t = ($x6 + $x2) & 0xFFFFFFFF;
            $x10 ^= (($t << 18) | ($t >> 14)) & 0xFFFFFFFF;
            $t = ($x15 + $x11) & 0xFFFFFFFF;
            $x3 ^= (($t << 7) | ($t >> 25)) & 0xFFFFFFFF;
            $t = ($x3 + $x15) & 0xFFFFFFFF;
            $x7 ^= (($t << 9) | ($t >> 23)) & 0xFFFFFFFF;
            $t = ($x7 + $x3) & 0xFFFFFFFF;
            $x11 ^= (($t << 13) | ($t >> 19)) & 0xFFFFFFFF;
            $t = ($x11 + $x7) & 0xFFFFFFFF;
            $x15 ^= (($t << 18) | ($t >> 14)) & 0xFFFFFFFF;
            $t = ($x0 + $x3) & 0xFFFFFFFF;
            $x1 ^= (($t << 7) | ($t >> 25)) & 0xFFFFFFFF;
            $t = ($x1 + $x0) & 0xFFFFFFFF;
            $x2 ^= (($t << 9) | ($t >> 23)) & 0xFFFFFFFF;
            $t = ($x2 + $x1) & 0xFFFFFFFF;
            $x3 ^= (($t << 13) | ($t >> 19)) & 0xFFFFFFFF;
            $t = ($x3 + $x2) & 0xFFFFFFFF;
            $x0 ^= (($t << 18) | ($t >> 14)) & 0xFFFFFFFF;
            $t = ($x5 + $x4) & 0xFFFFFFFF;
            $x6 ^= (($t << 7) | ($t >> 25)) & 0xFFFFFFFF;
            $t = ($x6 + $x5) & 0xFFFFFFFF;
            $x7 ^= (($t << 9) | ($t >> 23)) & 0xFFFFFFFF;
            $t = ($x7 + $x6) & 0xFFFFFFFF;
            $x4 ^= (($t << 13) | ($t >> 19)) & 0xFFFFFFFF;
            $t = ($x4 + $x7) & 0xFFFFFFFF;
            $x5 ^= (($t << 18) | ($t >> 14)) & 0xFFFFFFFF;
            $t = ($x10 + $x9) & 0xFFFFFFFF;
            $x11 ^= (($t << 7) | ($t >> 25)) & 0xFFFFFFFF;
            $t = ($x11 + $x10) & 0xFFFFFFFF;
            $x8 ^= (($t << 9) | ($t >> 23)) & 0xFFFFFFFF;
            $t = ($x8 + $x11) & 0xFFFFFFFF;
            $x9 ^= (($t << 13) | ($t >> 19)) & 0xFFFFFFFF;
            $t = ($x9 + $x8) & 0xFFFFFFFF;
            $x10 ^= (($t << 18) | ($t >> 14)) & 0xFFFFFFFF;
            $t = ($x15 + $x14) & 0xFFFFFFFF;
            $x12 ^= (($t << 7) | ($t >> 25)) & 0xFFFFFFFF;
            $t = ($x12 + $x15) & 0xFFFFFFFF;
            $x13 ^= (($t << 9) | ($t >> 23)) & 0xFFFFFFFF;
            $t = ($x13 + $x12) & 0xFFFFFFFF;
            $x14 ^= (($t << 13) | ($t >> 19)) & 0xFFFFFFFF;
            $t = ($x14 + $x13) & 0xFFFFFFFF;
            $x15 ^= (($t << 18) | ($t >> 14)) & 0xFFFFFFFF;
        }

        return [
            ($x0 + $in[0]) & 0xFFFFFFFF, ($x1 + $in[1]) & 0xFFFFFFFF, ($x2 + $in[2]) & 0xFFFFFFFF, ($x3 + $in[3]) & 0xFFFFFFFF,
            ($x4 + $in[4]) & 0xFFFFFFFF, ($x5 + $in[5]) & 0xFFFFFFFF, ($x6 + $in[6]) & 0xFFFFFFFF, ($x7 + $in[7]) & 0xFFFFFFFF,
            ($x8 + $in[8]) & 0xFFFFFFFF, ($x9 + $in[9]) & 0xFFFFFFFF, ($x10 + $in[10]) & 0xFFFFFFFF, ($x11 + $in[11]) & 0xFFFFFFFF,
            ($x12 + $in[12]) & 0xFFFFFFFF, ($x13 + $in[13]) & 0xFFFFFFFF, ($x14 + $in[14]) & 0xFFFFFFFF, ($x15 + $in[15]) & 0xFFFFFFFF,
        ];
    }
}
