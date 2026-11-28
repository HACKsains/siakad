/**
 * ==============================================================================
 * ILMUNA SIAKAD — FUNGSI UTILITAS WAKTU CLIENT-SIDE
 * ==============================================================================
 * Seluruh konstanta waktu bersumber langsung dari utils/time-utils.php
 * (diinjeksi otomatis ke window.SIAKAD_TIME_CONFIG oleh scan.php).
 * ==============================================================================
 */
(function (global) {
    'use strict';

    const cfg = global.SIAKAD_TIME_CONFIG || {};

    // KONSTANTA WAKTU (diambil langsung dari utils/time-utils.php)
    const CHECKIN_START_TIME = String(cfg.checkin_start_time || '');
    const CHECKIN_END_TIME = String(cfg.checkin_end_time || '');
    const LATE_THRESHOLD_TIME = String(cfg.late_threshold_time || '');
    const CHECKOUT_START_TIME = String(cfg.checkout_start_time || '');
    const CHECKOUT_END_TIME = String(cfg.checkout_end_time || '');
    const SPECIAL_CHECKOUT_END_TIME = String(cfg.special_checkout_end_time || '');

    // FUNGSI UTILITAS WAKTU
    const timeToMinutes = (timeString) => {
        const normalizedTime = String(timeString || '00:00').replace(/\./g, ':');
        const [hours, minutes] = normalizedTime.split(':').map(Number);
        return (hours || 0) * 60 + (minutes || 0);
    };

    const isTimeBetween = (currentTime, startTime, endTime) => {
        const current = timeToMinutes(currentTime);
        const start = timeToMinutes(startTime);
        const end = timeToMinutes(endTime);
        return current >= start && current <= end;
    };

    const isTimeAfter = (currentTime, targetTime) => {
        return timeToMinutes(currentTime) > timeToMinutes(targetTime);
    };

    const isTimeBefore = (currentTime, targetTime) => {
        return timeToMinutes(currentTime) < timeToMinutes(targetTime);
    };

    const calculateLateDuration = (currentTime) => {
        const normalizedTime = String(currentTime || '00:00').replace(/\./g, ':');
        const currentMinutes = timeToMinutes(normalizedTime);
        const thresholdMinutes = timeToMinutes(LATE_THRESHOLD_TIME);

        if (currentMinutes <= thresholdMinutes) {
            return '';
        }

        const lateMinutes = currentMinutes - thresholdMinutes;
        const hoursLate = Math.floor(lateMinutes / 60);
        const minutesLate = lateMinutes % 60;

        if (hoursLate > 0) {
            return `${hoursLate} jam ${minutesLate} menit`;
        }
        return `${minutesLate} menit`;
    };

    const calculateTimeDifference = (startTime, endTime) => {
        const startMinutes = timeToMinutes(startTime);
        const endMinutes = timeToMinutes(endTime);
        return (endMinutes - startMinutes) / 60;
    };

    const resolveKioskTimeMode = (currentTime) => {
        if (isTimeBetween(currentTime, CHECKIN_START_TIME, CHECKIN_END_TIME)) {
            const isLate = isTimeAfter(currentTime, LATE_THRESHOLD_TIME);
            return {
                mode: 'CHECK-IN',
                isLate,
                lateDuration: isLate ? calculateLateDuration(currentTime) : '',
                label: isLate
                    ? `CHECK-IN TERLAMBAT (> ${LATE_THRESHOLD_TIME})`
                    : `CHECK-IN NORMAL (${CHECKIN_START_TIME}–${LATE_THRESHOLD_TIME})`
            };
        }
        if (isTimeBetween(currentTime, CHECKOUT_START_TIME, CHECKOUT_END_TIME)) {
            return {
                mode: 'CHECK-OUT',
                isLate: false,
                lateDuration: '',
                label: `CHECK-OUT NORMAL (${CHECKOUT_START_TIME}–${CHECKOUT_END_TIME})`
            };
        }
        if (isTimeAfter(currentTime, CHECKOUT_END_TIME) && !isTimeAfter(currentTime, SPECIAL_CHECKOUT_END_TIME)) {
            return {
                mode: 'CHECK-OUT',
                isLate: false,
                lateDuration: '',
                label: `CHECK-OUT KHUSUS (${CHECKOUT_END_TIME}–${SPECIAL_CHECKOUT_END_TIME})`
            };
        }
        return {
            mode: 'TUTUP',
            isLate: false,
            lateDuration: '',
            label: `Check-in ${CHECKIN_START_TIME}–${CHECKIN_END_TIME} · Check-out ${CHECKOUT_START_TIME}–${SPECIAL_CHECKOUT_END_TIME}`
        };
    };

    global.SiakadTimeUtils = {
        CHECKIN_START_TIME,
        CHECKIN_END_TIME,
        LATE_THRESHOLD_TIME,
        CHECKOUT_START_TIME,
        CHECKOUT_END_TIME,
        SPECIAL_CHECKOUT_END_TIME,
        timeToMinutes,
        isTimeBetween,
        isTimeAfter,
        isTimeBefore,
        calculateLateDuration,
        calculateTimeDifference,
        resolveKioskTimeMode
    };
})(window);
