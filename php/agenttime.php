<?php
// Availability examination against agents.agenttime.
//
// agenttime holds either
//   - the 7-day weekly timetable (7-day ahead stripe):
//       {"weekly":1,"days":{"mon":["10-12","12-15"],"tue":[],...,"sun":[]}}
//     matched day-aware: the agent's own timezone decides weekday + shift
//   - the legacy format: 'never' or a comma list of shifts ("10-12,12-15")
//     matched day-agnostic, exactly as before the stripe existed.
//
// Used by the frontpage count, question/index.php (count),
// question/sendquestion.php (agent pick) -- and ready for forwardMail.php.
declare(strict_types=1);

if (!function_exists('agenttimeHourToSlot')) {
    function agenttimeHourToSlot(int $hour): string {
        if ($hour >= 0 && $hour < 6) return '0-6';
        if ($hour >= 6 && $hour < 10) return '6-10';
        if ($hour >= 10 && $hour < 12) return '10-12';
        if ($hour >= 12 && $hour < 15) return '12-15';
        if ($hour >= 15 && $hour < 18) return '15-18';
        if ($hour >= 18 && $hour < 20) return '18-20';
        if ($hour >= 20 && $hour < 22) return '20-22';
        return '22-24';
    }
}

if (!function_exists('agentLocalInfo')) {
    // The agent's current local shift slot and weekday (lowercase, mon..sun).
    // Returns null for 'none' (no timezone set); falls back to UTC when the
    // stored timezone string is invalid.
    function agentLocalInfo(string $tzone): ?array {
        if ($tzone === 'none' || $tzone === '') return null;
        try {
            $dt = new DateTimeImmutable('now', new DateTimeZone($tzone));
        } catch (Throwable $e) {
            $dt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }
        return [
            'slot'  => agenttimeHourToSlot((int)$dt->format('G')),
            'wday'  => strtolower($dt->format('D')), // mon, tue, ... sun
        ];
    }
}

if (!function_exists('agenttimeCovers')) {
    // Does the stored agenttime cover $slot on weekday $wday?
    function agenttimeCovers(string $agenttime, string $slot, string $wday): bool {
        $agenttime = trim($agenttime);
        if ($agenttime === '') return false;

        // 7-day weekly timetable: day-aware match
        if ($agenttime[0] === '{') {
            $d = json_decode($agenttime, true);
            if (is_array($d) && isset($d['days']) && is_array($d['days'])) {
                $daySlots = $d['days'][$wday] ?? null;
                return is_array($daySlots) && in_array($slot, $daySlots, true);
            }
            // unparseable JSON: fall through to the legacy string match
        }

        // legacy: 'never' or a comma list of shifts, all days equal
        if (strcasecmp($agenttime, 'never') === 0) return false;
        $slots = array_map('trim', explode(',', $agenttime));
        return in_array($slot, $slots, true);
    }
}

if (!function_exists('agentAvailableNow')) {
    // Is the agent available right now?
    // 'none' timezone: only legacy 'never' agents were ever matched by the
    // old SQL and they stay available, as before.
    function agentAvailableNow(string $agenttime, string $tzone): bool {
        $local = agentLocalInfo($tzone);
        if ($local === null) {
            return stripos($agenttime, 'never') !== false;
        }
        return agenttimeCovers($agenttime, $local['slot'], $local['wday']);
    }
}
?>
