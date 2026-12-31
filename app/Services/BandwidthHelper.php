<?php
declare(strict_types=1);

namespace App\Services;

final class BandwidthHelper
{
    private static function parseRateToKbps(string $token): int
    {
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([kKmMgG]?)$/', trim($token), $m)) {
            return 0;
        }
        $n = (float) $m[1];
        return match (strtoupper($m[2])) {
            'G' => (int) round($n * 1000000),
            'M' => (int) round($n * 1000),
            'K' => (int) round($n),
            default => (int) round($n * 1000),
        };
    }

    public static function parseMikrotikDurationToSeconds(string $dur): ?int
    {
        $raw = strtolower(trim($dur));
        if ($raw === '' || $raw === 'unlimited' || $raw === 'forever' || $raw === '0') {
            return 0;
        }
        if (preg_match('/^(\d+):([0-5]?\d):([0-5]?\d)$/', $raw, $hm)) {
            return ((int) $hm[1] * 3600) + ((int) $hm[2] * 60) + (int) $hm[3];
        }
        if (!preg_match_all('/(\d+)\s*(w|d|h|m|s)/', $raw, $matches, PREG_SET_ORDER)) {
            if (ctype_digit($raw)) {
                return (int) $raw;
            }
            return null;
        }
        $consumed = '';
        $total = 0;
        foreach ($matches as $m) {
            $consumed .= $m[0];
            $val = (int) $m[1];
            $total += match ($m[2]) {
                'w' => $val * 604800,
                'd' => $val * 86400,
                'h' => $val * 3600,
                'm' => $val * 60,
                's' => $val,
                default => 0,
            };
        }
        if (preg_replace('/\s+/', '', $consumed) !== preg_replace('/\s+/', '', $raw)) {
            return null;
        }
        return $total > 0 ? $total : null;
    }

    public static function parseRateLimitPair(string $rateStr): ?array
    {
        $raw = preg_replace('/\s+/', ' ', trim($rateStr));
        if ($raw === '') {
            return null;
        }
        $tokens = explode(' ', $raw);
        $basePair = $tokens[0] ?? '';
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([kKmMgG]?)\s*\/\s*(\d+(?:\.\d+)?)\s*([kKmMgG]?)$/', $basePair, $m)) {
            return null;
        }
        $uUnit = $m[2] !== '' ? (strtolower($m[2]) === 'k' ? 'k' : strtoupper($m[2])) : 'M';
        $dUnit = $m[4] !== '' ? (strtolower($m[4]) === 'k' ? 'k' : strtoupper($m[4])) : 'M';
        $upTok = $m[1] . $uUnit;
        $downTok = $m[3] . $dUnit;
        $upK = self::parseRateToKbps($upTok);
        $downK = self::parseRateToKbps($downTok);
        if ($upK <= 0 || $downK <= 0) {
            return null;
        }
        if (count($tokens) > 6) {
            return null;
        }
        $pairRe = '/^\d+(?:\.\d+)?[kKmMgG]?\/\d+(?:\.\d+)?[kKmMgG]?$/';
        for ($i = 1; $i < count($tokens); $i++) {
            $t = $tokens[$i];
            if ($i === 4) {
                if (!ctype_digit($t) || (int) $t < 1 || (int) $t > 8) {
                    return null;
                }
            } elseif ($i === 3) {
                if (!preg_match('/^\d+\/\d+$/', $t)) {
                    return null;
                }
            } else {
                if (!preg_match($pairRe, $t)) {
                    return null;
                }
            }
        }
        $normalized = count($tokens) > 1
            ? ($upTok . '/' . $downTok . ' ' . implode(' ', array_slice($tokens, 1)))
            : "{$upTok}/{$downTok}";

        return [
            'normalized' => $normalized,
            'is_full' => count($tokens) > 1,
            'up_mbps' => max(1, (int) ceil($upK / 1000)),
            'down_mbps' => max(1, (int) ceil($downK / 1000)),
        ];
    }

    public static function buildRateLimitString(array $pkg): string
    {
        $explicitRate = trim((string) ($pkg['rate_limit_str'] ?? ''));
        if ($explicitRate !== '' && str_contains($explicitRate, ' ')) {
            return $explicitRate;
        }
        $burstRaw = trim((string) ($pkg['burst_limit'] ?? ''));
        if ($explicitRate !== '' && ($burstRaw === '' || $burstRaw === '-')) {
            return $explicitRate;
        }
        $down = max(1, (int) ($pkg['speed_down_mbps'] ?? 30));
        $up = max(1, (int) ($pkg['speed_up_mbps'] ?? 15));
        $base = $explicitRate !== '' ? $explicitRate : "{$up}M/{$down}M";

        if ($burstRaw === '' || $burstRaw === '-') {
            return $base;
        }

        $burstUp = (int) round($up * 1.5);
        $burstDown = (int) round($down * 1.5);
        $burstNorm = "{$burstUp}M/{$burstDown}M";
        if (preg_match('/^(\d+)\s*([kKmMgG]?)\s*\/\s*(\d+)\s*([kKmMgG]?)$/', $burstRaw, $m)) {
            $t1 = $m[1] . strtoupper($m[2] ?: 'M');
            $t2 = $m[3] . strtoupper($m[4] ?: 'M');
            $k1 = self::parseRateToKbps($t1);
            $k2 = self::parseRateToKbps($t2);
            if ($k1 > $k2 && $down > $up) {
                [$t1, $t2] = [$t2, $t1];
                [$k1, $k2] = [$k2, $k1];
            }
            $bUpM = max($up, (int) ceil($k1 / 1000));
            $bDownM = max($down, (int) ceil($k2 / 1000));
            $burstNorm = "{$bUpM}M/{$bDownM}M";
        }

        $threshRaw = trim((string) ($pkg['burst_threshold'] ?? ''));
        if (preg_match('/^(\d+)\s*([kKmMgG]?)\s*\/\s*(\d+)\s*([kKmMgG]?)$/', $threshRaw, $tm)) {
            $tk1 = self::parseRateToKbps($tm[1] . strtoupper($tm[2] ?: 'M'));
            $tk2 = self::parseRateToKbps($tm[3] . strtoupper($tm[4] ?: 'M'));
            if ($tk1 > $tk2 && $down > $up) {
                [$tk1, $tk2] = [$tk2, $tk1];
            }
            $tUpM = max(1, min($up, (int) floor($tk1 / 1000)));
            $tDownM = max(1, min($down, (int) floor($tk2 / 1000)));
            $threshNorm = "{$tUpM}M/{$tDownM}M";
        } else {
            $tUp = max(1, (int) round($up * 0.75));
            $tDown = max(1, (int) round($down * 0.75));
            $threshNorm = "{$tUp}M/{$tDown}M";
        }

        $bTime = trim((string) ($pkg['burst_time'] ?? '16/16'));
        if (!preg_match('/^\d+\/\d+$/', $bTime)) {
            $bTime = '16/16';
        }
        $prio = max(1, min(8, (int) ($pkg['priority'] ?? (($pkg['category'] ?? 'pppoe') === 'dedicated' ? 1 : 8))));

        return "{$base} {$burstNorm} {$threshNorm} {$bTime} {$prio}";
    }
}
