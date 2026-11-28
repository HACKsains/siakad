<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — KONSTANTA & UTILITAS WAKTU PRESENSI HARIAN (PURE PHP UTILS)
 * ==============================================================================
 * Satu-satunya sumber konstanta batas waktu (Single Source of Truth) untuk
 * seluruh Kiosk (PHP backend & JS frontend otomatis mengambil dari file ini).
 * (100% Tanpa Database)
 * ==============================================================================
 */

// KONSTANTA WAKTU (Format HH:MM WIB — ubah di sini saja)
if (!defined('CHECKIN_START_TIME'))        define('CHECKIN_START_TIME', '06:00');
if (!defined('LATE_THRESHOLD_TIME'))       define('LATE_THRESHOLD_TIME', '07:10');
if (!defined('CHECKIN_END_TIME'))          define('CHECKIN_END_TIME', '07:20');
if (!defined('CHECKOUT_START_TIME'))       define('CHECKOUT_START_TIME', '15:10');
if (!defined('CHECKOUT_END_TIME'))         define('CHECKOUT_END_TIME', '16:00');
if (!defined('SPECIAL_CHECKOUT_END_TIME')) define('SPECIAL_CHECKOUT_END_TIME', '17:00');

// KONSTANTA PERILAKU KIOSK
if (!defined('KIOSK_COOLDOWN_SECONDS'))      define('KIOSK_COOLDOWN_SECONDS', 60);
if (!defined('KIOSK_TTS_ENABLED'))           define('KIOSK_TTS_ENABLED', true);
if (!defined('KIOSK_WELCOME_MUSIC_ENABLED')) define('KIOSK_WELCOME_MUSIC_ENABLED', true);
if (!defined('KIOSK_REQUIRE_LATE_SLIP'))     define('KIOSK_REQUIRE_LATE_SLIP', true);
if (!defined('KIOSK_LOGOUT_PIN'))            define('KIOSK_LOGOUT_PIN', '20262811');

// ==============================================================================
// FUNGSI UTILITAS WAKTU
// ==============================================================================

if (!function_exists('timeToMinutes')) {
    function timeToMinutes(string $timeString): int {
        $normalizedTime = str_replace('.', ':', trim($timeString));
        $parts = explode(':', $normalizedTime);
        $hours = (int)($parts[0] ?? 0);
        $minutes = (int)($parts[1] ?? 0);
        return ($hours * 60) + $minutes;
    }
}

if (!function_exists('isTimeBetween')) {
    function isTimeBetween(string $currentTime, string $startTime, string $endTime): bool {
        $current = timeToMinutes($currentTime);
        $start   = timeToMinutes($startTime);
        $end     = timeToMinutes($endTime);
        return $current >= $start && $current <= $end;
    }
}

if (!function_exists('isTimeAfter')) {
    function isTimeAfter(string $currentTime, string $targetTime): bool {
        return timeToMinutes($currentTime) > timeToMinutes($targetTime);
    }
}

if (!function_exists('isTimeBefore')) {
    function isTimeBefore(string $currentTime, string $targetTime): bool {
        return timeToMinutes($currentTime) < timeToMinutes($targetTime);
    }
}

if (!function_exists('calculateLateMinutes')) {
    function calculateLateMinutes(string $currentTime): int {
        $currentMinutes   = timeToMinutes($currentTime);
        $thresholdMinutes = timeToMinutes(LATE_THRESHOLD_TIME);
        if ($currentMinutes <= $thresholdMinutes) {
            return 0;
        }
        return $currentMinutes - $thresholdMinutes;
    }
}

if (!function_exists('calculateLateDuration')) {
    function calculateLateDuration(string $currentTime): string {
        $lateMinutes = calculateLateMinutes($currentTime);
        if ($lateMinutes <= 0) {
            return '';
        }
        $hoursLate   = intdiv($lateMinutes, 60);
        $minutesLate = $lateMinutes % 60;
        if ($hoursLate > 0) {
            return "{$hoursLate} jam {$minutesLate} menit";
        }
        return "{$minutesLate} menit";
    }
}

if (!function_exists('calculateTimeDifference')) {
    function calculateTimeDifference(string $startTime, string $endTime): float {
        $startMinutes = timeToMinutes($startTime);
        $endMinutes   = timeToMinutes($endTime);
        return ($endMinutes - $startMinutes) / 60.0;
    }
}

if (!function_exists('getKioskTimeConfig')) {
    function getKioskTimeConfig(): array {
        return [
            'checkin_start_time'        => CHECKIN_START_TIME,
            'late_threshold_time'       => LATE_THRESHOLD_TIME,
            'checkin_end_time'          => CHECKIN_END_TIME,
            'checkout_start_time'       => CHECKOUT_START_TIME,
            'checkout_end_time'         => CHECKOUT_END_TIME,
            'special_checkout_end_time' => SPECIAL_CHECKOUT_END_TIME,
            'cooldown_seconds'          => KIOSK_COOLDOWN_SECONDS,
            'tts_enabled'               => KIOSK_TTS_ENABLED ? 1 : 0,
            'welcome_music_enabled'     => KIOSK_WELCOME_MUSIC_ENABLED ? 1 : 0,
            'require_late_slip'         => KIOSK_REQUIRE_LATE_SLIP ? 1 : 0,
        ];
    }
}

if (!function_exists('resolveKioskTimeMode')) {
    function resolveKioskTimeMode(?string $currentTime = null): array {
        $now = $currentTime ?? date('H:i');

        if (isTimeBetween($now, CHECKIN_START_TIME, CHECKIN_END_TIME)) {
            $isLate      = isTimeAfter($now, LATE_THRESHOLD_TIME);
            $lateMinutes = $isLate ? calculateLateMinutes($now) : 0;
            $lateText    = $isLate ? calculateLateDuration($now) : '';
            return [
                'mode'                => 'CHECK-IN',
                'is_late'             => $isLate,
                'late_minutes'        => $lateMinutes,
                'late_duration_text'  => $lateText,
                'is_special_checkout' => 0,
                'window_label'        => $isLate
                    ? ('CHECK-IN TERLAMBAT (> ' . LATE_THRESHOLD_TIME . ')')
                    : ('CHECK-IN NORMAL (' . CHECKIN_START_TIME . ' - ' . LATE_THRESHOLD_TIME . ')'),
            ];
        }

        if (isTimeBetween($now, CHECKOUT_START_TIME, CHECKOUT_END_TIME)) {
            return [
                'mode'                => 'CHECK-OUT',
                'is_late'             => false,
                'late_minutes'        => 0,
                'late_duration_text'  => '',
                'is_special_checkout' => 0,
                'window_label'        => 'CHECK-OUT NORMAL (' . CHECKOUT_START_TIME . ' - ' . CHECKOUT_END_TIME . ')',
            ];
        }

        if (isTimeAfter($now, CHECKOUT_END_TIME) && !isTimeAfter($now, SPECIAL_CHECKOUT_END_TIME)) {
            return [
                'mode'                => 'CHECK-OUT',
                'is_late'             => false,
                'late_minutes'        => 0,
                'late_duration_text'  => '',
                'is_special_checkout' => 1,
                'window_label'        => 'CHECK-OUT KHUSUS (' . CHECKOUT_END_TIME . ' - ' . SPECIAL_CHECKOUT_END_TIME . ')',
            ];
        }

        return [
            'mode'                => 'TUTUP',
            'is_late'             => false,
            'late_minutes'        => 0,
            'late_duration_text'  => '',
            'is_special_checkout' => 0,
            'window_label'        => 'Di luar jam presensi',
        ];
    }
}

if (!function_exists('verifyKioskLogoutPin')) {
    function verifyKioskLogoutPin(string $pin): bool {
        return hash_equals((string)KIOSK_LOGOUT_PIN, trim($pin));
    }
}
