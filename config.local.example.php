<?php
/**
 * ==============================================================================
 * TEMPLATE CONFIG LOKAL / PRODUKSI (Salin menjadi config.local.php — gitignored)
 * ==============================================================================
 */

// Override Payment Gateway Production / Sandbox (jangan simpan secret di config.php)
define('PG_ENABLED', true);
define('PG_PROVIDER', 'midtrans');
define('PG_MODE', 'production'); // 'sandbox' atau 'production'
define('PG_MERCHANT_ID', '');
define('PG_CLIENT_KEY', 'ISI_MIDTRANS_CLIENT_KEY');
define('PG_SERVER_KEY', 'ISI_MIDTRANS_SERVER_KEY');
define('PG_WEBHOOK_SECRET', '');
define('GSM_BANK_INFO', 'BSI 7123456789 a.n. Bendahara GSM Ilmuna');
