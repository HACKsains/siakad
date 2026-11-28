<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — ROLE-AWARE SIDEBAR & MOBILE MENU CONFIGURATION
 * ==============================================================================
 * Empat Peran Resmi SIAKAD (Tupoksi Terpisah Tegas):
 *   1. admin      : Seluruh pengelolaan SIAKAD
 *   2. bendahara  : Murni Keuangan GSM (Monitoring & Tagihan GSM, Tarif GSM & Gateway, Buku Mutasi Kas GSM)
 *   3. guru_bk    : Murni Ke-BK-an (Kedisiplinan, Keterlambatan & Pembinaan BK + Matrix Absensi & Perizinan Siswa)
 *   4. orang_tua  : Murni Portal Orang Tua / Wali (Tagihan & Mutasi GSM, Absensi Harian Anak, Nilai & E-Rapor Anak)
 * ==============================================================================
 */
if (!defined('BASE_PATH')) {
    exit;
}

$sidebarMenus = [

    /* ======================================================================
     * 1. ADMIN (AKSES PENUH SIAKAD)
     * ====================================================================== */
    'admin' => [
        ['type' => 'category', 'label' => 'Ringkasan'],
        [
            'type'  => 'item',
            'label' => 'Dashboard SIAKAD',
            'href'  => BASE_URL . '/dashboard/admin',
            'icon'  => 'solar:widget-5-bold',
            'route' => 'index',
        ],

        ['type' => 'category', 'label' => 'Pembayaran GSM Bulanan'],
        [
            'type'  => 'item',
            'label' => 'Monitoring & Tagihan GSM',
            'href'  => BASE_URL . '/dashboard/admin/gsm-monitoring',
            'icon'  => 'solar:wallet-money-bold',
            'route' => 'gsm-monitoring',
            'badge' => ['text' => 'GSM'],
        ],
        [
            'type'  => 'item',
            'label' => 'Tarif GSM & Gateway',
            'href'  => BASE_URL . '/dashboard/admin/gsm-tarif',
            'icon'  => 'solar:card-transfer-bold',
            'route' => 'gsm-tarif',
        ],
        [
            'type'  => 'item',
            'label' => 'Buku Mutasi Kas GSM',
            'href'  => BASE_URL . '/dashboard/admin/gsm-mutasi',
            'icon'  => 'solar:bill-list-bold',
            'route' => 'gsm-mutasi',
            'badge' => ['text' => 'KAS', 'style' => 'background: rgba(16, 185, 129, 0.15); color: #059669; box-shadow: none;'],
        ],

        ['type' => 'category', 'label' => 'Absensi, Kiosk & BK'],
        [
            'type'  => 'item',
            'label' => 'Buka Kiosk Scanner',
            'href'  => BASE_URL . '/scan',
            'icon'  => 'solar:scanner-bold',
            'route' => 'scan',
            'badge' => ['text' => 'LIVE', 'style' => 'background: rgba(16, 185, 129, 0.16); color: #059669; box-shadow: none;'],
        ],
        [
            'type'  => 'item',
            'label' => 'Matrix Absensi & Perizinan',
            'href'  => BASE_URL . '/dashboard/admin/absensi-harian',
            'icon'  => 'solar:checklist-minimalistic-bold',
            'route' => 'absensi-harian',
        ],
        [
            'type'  => 'item',
            'label' => 'Kedisiplinan & Konseling BK',
            'href'  => BASE_URL . '/dashboard/admin/bk-kedisiplinan',
            'icon'  => 'solar:shield-warning-bold',
            'route' => 'bk-kedisiplinan',
            'badge' => ['text' => 'BK', 'style' => 'background: rgba(82, 178, 220, 0.18); color: #0D7A87; box-shadow: none;'],
        ],
        [
            'type'  => 'item',
            'label' => 'Manajemen Kartu RFID',
            'href'  => BASE_URL . '/dashboard/admin/rfid-management',
            'icon'  => 'solar:card-2-bold',
            'route' => 'rfid-management',
            'badge' => ['text' => 'NFC', 'style' => 'background: rgba(13, 122, 135, 0.15); color: #0D7A87; box-shadow: none;'],
        ],
        [
            'type'  => 'item',
            'label' => 'Cetak Kartu Pelajar B5',
            'href'  => BASE_URL . '/dashboard/admin/kartu-pelajar',
            'icon'  => 'solar:user-id-bold',
            'route' => 'kartu-pelajar',
        ],

        ['type' => 'category', 'label' => 'Akademik & Kesiswaan'],
        [
            'type'  => 'item',
            'label' => 'Leger & E-Rapor Resmi',
            'href'  => BASE_URL . '/dashboard/admin/erapor',
            'icon'  => 'solar:diploma-verified-bold',
            'route' => 'erapor',
        ],
        [
            'type'  => 'item',
            'label' => 'Buku Induk & Mutasi',
            'href'  => BASE_URL . '/dashboard/admin/buku-induk',
            'icon'  => 'solar:square-academic-cap-2-bold',
            'route' => 'buku-induk',
        ],
        [
            'type'  => 'item',
            'label' => 'Sinkron Master LMS & SSO',
            'href'  => BASE_URL . '/dashboard/admin/sync-master',
            'icon'  => 'solar:refresh-circle-bold',
            'route' => 'sync-master',
            'badge' => ['text' => 'SYNC', 'style' => 'background: rgba(82, 178, 220, 0.16); color: #0D7A87; box-shadow: none;'],
        ],

        ['type' => 'category', 'label' => 'Sistem'],
        [
            'type'  => 'item',
            'label' => 'Pindah Peran',
            'href'  => BASE_URL . '/gateway?force=1',
            'icon'  => 'solar:users-group-two-rounded-bold',
            'route' => '',
        ],
    ],

    /* ======================================================================
     * 2. BENDAHARA GSM (MURNI HANYA KEUANGAN GSM — TANPA ABSENSI / NON-KEUANGAN)
     * ====================================================================== */
    'bendahara' => [
        ['type' => 'category', 'label' => 'Keuangan GSM'],
        [
            'type'  => 'item',
            'label' => 'Monitoring & Tagihan GSM',
            'href'  => BASE_URL . '/dashboard/admin/gsm-monitoring',
            'icon'  => 'solar:wallet-money-bold',
            'route' => 'gsm-monitoring',
            'badge' => ['text' => 'GSM'],
        ],
        [
            'type'  => 'item',
            'label' => 'Tarif GSM & Gateway',
            'href'  => BASE_URL . '/dashboard/admin/gsm-tarif',
            'icon'  => 'solar:card-transfer-bold',
            'route' => 'gsm-tarif',
        ],
        [
            'type'  => 'item',
            'label' => 'Buku Mutasi Kas GSM',
            'href'  => BASE_URL . '/dashboard/admin/gsm-mutasi',
            'icon'  => 'solar:bill-list-bold',
            'route' => 'gsm-mutasi',
            'badge' => ['text' => 'KAS', 'style' => 'background: rgba(16, 185, 129, 0.15); color: #059669; box-shadow: none;'],
        ],
        ['type' => 'category', 'label' => 'Sistem'],
        [
            'type'  => 'item',
            'label' => 'Pindah Peran',
            'href'  => BASE_URL . '/gateway?force=1',
            'icon'  => 'solar:users-group-two-rounded-bold',
            'route' => '',
        ],
    ],

    /* ======================================================================
     * 3. GURU BK (MURNI HANYA KE-BK-AN: KEDISIPLINAN, PELANGGARAN, KETERLAMBATAN & ABSENSI/PERIZINAN)
     * ====================================================================== */
    'guru_bk' => [
        ['type' => 'category', 'label' => 'Bimbingan & Konseling (BK)'],
        [
            'type'  => 'item',
            'label' => 'Kedisiplinan & Pembinaan BK',
            'href'  => BASE_URL . '/dashboard/admin/bk-kedisiplinan',
            'icon'  => 'solar:shield-warning-bold',
            'route' => 'bk-kedisiplinan',
            'badge' => ['text' => 'BK'],
        ],
        [
            'type'  => 'item',
            'label' => 'Absensi, Terlambat & Perizinan',
            'href'  => BASE_URL . '/dashboard/admin/absensi-harian',
            'icon'  => 'solar:checklist-minimalistic-bold',
            'route' => 'absensi-harian',
        ],
        ['type' => 'category', 'label' => 'Sistem'],
        [
            'type'  => 'item',
            'label' => 'Pindah Peran',
            'href'  => BASE_URL . '/gateway?force=1',
            'icon'  => 'solar:users-group-two-rounded-bold',
            'route' => '',
        ],
    ],

    /* ======================================================================
     * 4. ORANG TUA / WALI (MULTI-ANAK)
     * ====================================================================== */
    'orang_tua' => [
        ['type' => 'category', 'label' => 'Portal Orang Tua'],
        [
            'type'  => 'item',
            'label' => 'Tagihan & Mutasi GSM',
            'href'  => BASE_URL . '/dashboard/orang-tua',
            'icon'  => 'solar:wallet-money-bold',
            'route' => 'index',
            'badge' => ['text' => 'GSM'],
        ],
        [
            'type'  => 'item',
            'label' => 'Absensi Harian Anak',
            'href'  => BASE_URL . '/dashboard/orang-tua/absensi-harian',
            'icon'  => 'solar:calendar-mark-bold',
            'route' => 'absensi-harian',
        ],
        [
            'type'  => 'item',
            'label' => 'Nilai & E-Rapor Anak',
            'href'  => BASE_URL . '/dashboard/orang-tua/erapor',
            'icon'  => 'solar:diploma-verified-bold',
            'route' => 'erapor',
        ],
        ['type' => 'category', 'label' => 'Sistem'],
        [
            'type'  => 'item',
            'label' => 'Pindah Peran',
            'href'  => BASE_URL . '/gateway?force=1',
            'icon'  => 'solar:users-group-two-rounded-bold',
            'route' => '',
        ],
    ],
];

$mobileNavMenus = [
    'admin' => [
        'primary' => [
            ['label' => 'Dash',    'icon' => 'solar:widget-5-bold',              'href' => BASE_URL . '/dashboard/admin',                'match' => 'index'],
            ['label' => 'GSM',     'icon' => 'solar:wallet-money-bold',          'href' => BASE_URL . '/dashboard/admin/gsm-monitoring', 'match' => 'gsm-monitoring'],
            ['label' => 'Absensi', 'icon' => 'solar:checklist-minimalistic-bold','href' => BASE_URL . '/dashboard/admin/absensi-harian', 'match' => 'absensi-harian'],
            ['label' => 'BK',      'icon' => 'solar:shield-warning-bold',        'href' => BASE_URL . '/dashboard/admin/bk-kedisiplinan','match' => 'bk-kedisiplinan'],
        ],
    ],
    'bendahara' => [
        'primary' => [
            ['label' => 'Tagihan', 'icon' => 'solar:wallet-money-bold',          'href' => BASE_URL . '/dashboard/admin/gsm-monitoring', 'match' => 'gsm-monitoring'],
            ['label' => 'Tarif',   'icon' => 'solar:card-transfer-bold',         'href' => BASE_URL . '/dashboard/admin/gsm-tarif',      'match' => 'gsm-tarif'],
            ['label' => 'Mutasi',  'icon' => 'solar:bill-list-bold',             'href' => BASE_URL . '/dashboard/admin/gsm-mutasi',     'match' => 'gsm-mutasi'],
            ['label' => 'Peran',   'icon' => 'solar:users-group-two-rounded-bold','href' => BASE_URL . '/gateway?force=1',               'match' => 'gateway'],
        ],
    ],
    'guru_bk' => [
        'primary' => [
            ['label' => 'BK & Skor','icon' => 'solar:shield-warning-bold',        'href' => BASE_URL . '/dashboard/admin/bk-kedisiplinan','match' => 'bk-kedisiplinan'],
            ['label' => 'Absensi',  'icon' => 'solar:checklist-minimalistic-bold','href' => BASE_URL . '/dashboard/admin/absensi-harian', 'match' => 'absensi-harian'],
            ['label' => 'Peran',    'icon' => 'solar:users-group-two-rounded-bold','href' => BASE_URL . '/gateway?force=1',               'match' => 'gateway'],
        ],
    ],
    'orang_tua' => [
        'primary' => [
            ['label' => 'GSM',     'icon' => 'solar:wallet-money-bold',          'href' => BASE_URL . '/dashboard/orang-tua',                'match' => 'index'],
            ['label' => 'Absensi', 'icon' => 'solar:calendar-mark-bold',         'href' => BASE_URL . '/dashboard/orang-tua/absensi-harian', 'match' => 'absensi-harian'],
            ['label' => 'E-Rapor', 'icon' => 'solar:diploma-verified-bold',      'href' => BASE_URL . '/dashboard/orang-tua/erapor',         'match' => 'erapor'],
            ['label' => 'Peran',   'icon' => 'solar:users-group-two-rounded-bold','href' => BASE_URL . '/gateway?force=1',                   'match' => 'gateway'],
        ],
    ],
];
