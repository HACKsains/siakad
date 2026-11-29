<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PLUGGABLE PAYMENT GATEWAY ADAPTER & GSM SETTLEMENT ENGINE
 * ==============================================================================
 * Mendukung: Midtrans | Xendit | Tripay | Duitku (Mode Sandbox & Production)
 * + Built-in Sandbox Interactive Checkout Simulator (jika Server Key kosong di mode Sandbox)
 * + Atomic GSM Settlement (Update gsm_tagihan -> gsm_pembayaran -> gsm_mutasi_kas -> Gmail)
 * ==============================================================================
 */

if (!defined('BASE_PATH')) {
    require_once __DIR__ . '/../config.php';
}
require_once BASE_PATH . '/includes/mail-engine.php';

function siakad_pg_config(?PDO $pdo = null): array {
    return [
        'enabled'        => defined('PG_ENABLED') ? (bool)PG_ENABLED : true,
        'provider'       => strtolower(trim((string)(defined('PG_PROVIDER') ? PG_PROVIDER : 'midtrans'))),
        'mode'           => strtolower(trim((string)(defined('PG_MODE') ? PG_MODE : 'sandbox'))),
        'merchant_id'    => trim((string)(defined('PG_MERCHANT_ID') ? PG_MERCHANT_ID : '')),
        'client_key'     => trim((string)(defined('PG_CLIENT_KEY') ? PG_CLIENT_KEY : '')),
        'server_key'     => trim((string)(defined('PG_SERVER_KEY') ? PG_SERVER_KEY : '')),
        'webhook_secret' => trim((string)(defined('PG_WEBHOOK_SECRET') ? PG_WEBHOOK_SECRET : '')),
    ];
}

function siakad_generate_gsm_kode(string $prefix = 'GSM'): string {
    return $prefix . '-' . date('Ym') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
}

/**
 * Salin aturan tarif GSM aktif dari TP lama ke TP baru jika di TP baru belum ada aturan tarif
 */
function siakad_gsm_clone_tarif_to_tp(PDO $pdo, string $fromTp, string $toTp): void {
    if ($fromTp === '' || $toTp === '' || $fromTp === $toTp) return;
    $stChk = $pdo->prepare("SELECT COUNT(*) FROM gsm_tarif WHERE tahun_pelajaran = :tp");
    $stChk->execute(['tp' => $toTp]);
    if ((int)$stChk->fetchColumn() > 0) return;

    $stOld = $pdo->prepare("SELECT * FROM gsm_tarif WHERE tahun_pelajaran = :tp AND is_active = 1");
    $stOld->execute(['tp' => $fromTp]);
    $oldRows = $stOld->fetchAll(PDO::FETCH_ASSOC);

    if (empty($oldRows)) {
        $defNom = (float)siakad_get_setting($pdo, 'gsm_default_nominal', 50000);
        $defDue = max(1, min(28, (int)siakad_get_setting($pdo, 'gsm_due_day', 10)));
        $stIns = $pdo->prepare("
            INSERT INTO gsm_tarif (tahun_pelajaran, id_kelas, nominal_bulanan, tanggal_jatuh_tempo, keterangan, is_active)
            VALUES (:tp, NULL, :nom, :due, :ket, 1)
        ");
        $stIns->execute([
            'tp'  => $toTp,
            'nom' => $defNom,
            'due' => $defDue,
            'ket' => 'Iuran Bulanan Gerakan Sekolah Mengaji (GSM) TP ' . $toTp,
        ]);
        return;
    }

    $stIns = $pdo->prepare("
        INSERT INTO gsm_tarif (tahun_pelajaran, id_kelas, nominal_bulanan, tanggal_jatuh_tempo, keterangan, is_active)
        VALUES (:tp, :kid, :nom, :due, :ket, 1)
    ");
    foreach ($oldRows as $r) {
        $stIns->execute([
            'tp'  => $toTp,
            'kid' => !empty($r['id_kelas']) ? (int)$r['id_kelas'] : null,
            'nom' => (float)$r['nominal_bulanan'],
            'due' => max(1, min(28, (int)$r['tanggal_jatuh_tempo'])),
            'ket' => (string)($r['keterangan'] ?: ('Iuran Bulanan GSM TP ' . $toTp)),
        ]);
    }
}

/**
 * Terbitkan otomatis tagihan GSM dari awal Tahun Pelajaran (Juli) s.d. bulan berjalan (atau minimal bulan pertama Juli untuk rollover TP baru)
 */
function siakad_gsm_provision_student_tp_bills(
    PDO $pdo,
    string $tp,
    ?int $onlySiswaId = null,
    ?int $upToYm = null,
    bool $forceFirstMonth = false
): int {
    $months = siakad_tahun_pelajaran_months($tp);
    if (empty($months)) return 0;

    $curYm = $upToYm ?? (((int)date('Y') * 100) + (int)date('n'));
    $targetMonths = [];
    foreach ($months as $idx => $m) {
        $mYm = ((int)$m['tahun'] * 100) + (int)$m['bulan'];
        if ($mYm <= $curYm || ($forceFirstMonth && $idx === 0)) {
            $targetMonths[] = $m;
        }
    }
    if (empty($targetMonths)) return 0;

    $stTf = $pdo->prepare("SELECT * FROM gsm_tarif WHERE tahun_pelajaran = :tp AND is_active = 1");
    $stTf->execute(['tp' => $tp]);
    $tarifDefault = [
        'nominal_bulanan'     => (float)siakad_get_setting($pdo, 'gsm_default_nominal', 50000),
        'tanggal_jatuh_tempo' => (int)siakad_get_setting($pdo, 'gsm_due_day', 10),
    ];
    $tarifByKelas = [];
    foreach ($stTf->fetchAll(PDO::FETCH_ASSOC) as $tf) {
        if (empty($tf['id_kelas'])) $tarifDefault = $tf;
        else $tarifByKelas[(int)$tf['id_kelas']] = $tf;
    }

    $sqlSw = "SELECT id, id_kelas, potongan_gsm_nominal FROM siakad_siswa WHERE status_siswa = 'Aktif'";
    $pSw   = [];
    if ($onlySiswaId !== null && $onlySiswaId > 0) {
        $sqlSw .= " AND id = :sid";
        $pSw['sid'] = $onlySiswaId;
    }
    $stSw = $pdo->prepare($sqlSw);
    $stSw->execute($pSw);
    $siswas = $stSw->fetchAll(PDO::FETCH_ASSOC);
    if (empty($siswas)) return 0;

    $stIns = $pdo->prepare("
        INSERT IGNORE INTO gsm_tagihan
        (kode_tagihan, id_siswa, id_kelas, tahun_pelajaran, bulan_angka, tahun_tagihan, nominal_dasar, potongan, nominal_tagihan, jatuh_tempo, status, lunas_at)
        VALUES (:kode, :sid, :kid, :tp, :bln, :thn, :dasar, :pot, :net, :jt, :stt, :lat)
    ");

    $created = 0;
    foreach ($siswas as $sw) {
        $sid   = (int)$sw['id'];
        $kid   = !empty($sw['id_kelas']) ? (int)$sw['id_kelas'] : null;
        $tf    = ($kid && isset($tarifByKelas[$kid])) ? $tarifByKelas[$kid] : $tarifDefault;
        $dasar = (float)$tf['nominal_bulanan'];
        $pot   = min($dasar, max(0, (float)($sw['potongan_gsm_nominal'] ?? 0)));
        $net   = max(0, $dasar - $pot);
        $dueD  = max(1, min(28, (int)$tf['tanggal_jatuh_tempo']));

        foreach ($targetMonths as $m) {
            $b      = (int)$m['bulan'];
            $y      = (int)$m['tahun'];
            $jt     = sprintf('%04d-%02d-%02d', $y, $b, $dueD);
            $kode   = sprintf('TAG-%04d%02d-%d', $y, $b, $sid);
            $status = ($net <= 0) ? 'dibebaskan' : 'belum_bayar';
            $lunas  = ($net <= 0) ? date('Y-m-d H:i:s') : null;
            $stIns->execute([
                'kode'  => $kode,
                'sid'   => $sid,
                'kid'   => $kid,
                'tp'    => $tp,
                'bln'   => $b,
                'thn'   => $y,
                'dasar' => $dasar,
                'pot'   => $pot,
                'net'   => $net,
                'jt'    => $jt,
                'stt'   => $status,
                'lat'   => $lunas,
            ]);
            if ($stIns->rowCount() > 0) $created++;
        }
    }
    return $created;
}

/**
 * Cek apakah 1 siswa sudah menyelesaikan seluruh 12 bulan (Juli-Juni) pada suatu TP.
 * Jika sudah lunas 12 bulan (1 tahun penuh), otomatis siapkan & buatkan tagihan dari awal (Juli) untuk TP berikutnya!
 */
function siakad_gsm_auto_rollover_student_if_completed(PDO $pdo, int $idSiswa, string $tp, ?string $nowDate = null): ?string {
    if ($idSiswa <= 0 || $tp === '') return null;
    $st = $pdo->prepare("
        SELECT COUNT(DISTINCT CONCAT(tahun_tagihan, '-', bulan_angka))
        FROM gsm_tagihan
        WHERE id_siswa = :sid
          AND tahun_pelajaran = :tp
          AND status IN ('lunas', 'dibebaskan')
    ");
    $st->execute(['sid' => $idSiswa, 'tp' => $tp]);
    $paidMonths = (int)$st->fetchColumn();
    if ($paidMonths < 12) {
        return null;
    }

    $nextTp = siakad_next_tahun_pelajaran($tp);
    $cal    = siakad_resolve_tp_from_date($nowDate);
    siakad_gsm_clone_tarif_to_tp($pdo, $tp, $nextTp);
    // Buatkan dari awal (minimal Juli pada TP berikutnya, atau s.d. bulan berjalan jika sudah masuk TP berikutnya)
    siakad_gsm_provision_student_tp_bills($pdo, $nextTp, $idSiswa, $cal['ym'], true);
    return $nextTp;
}

/**
 * Mesin Siklus Otomatis Tahun Pelajaran & Tagihan Bulanan GSM:
 * 1. Saat tanggal melewati Juni menuju Juli tahun berikutnya (misal 30 Juni 2027 -> 1 Juli 2027),
 *    otomatis menggulirkan tahun_pelajaran_aktif ke TP berikutnya (2027/2028), menyalin tarif,
 *    dan menerbitkan tagihan baru dari awal (Juli).
 * 2. Memastikan tagihan siswa aktif dari awal TP (Juli) s.d. bulan hari ini selalu tersedia.
 * 3. Siswa yang sudah melunasi 12 bulan penuh otomatis dibuatkan siklus TP berikutnya dari awal (Juli).
 */
function siakad_gsm_ensure_cycle_and_bills(PDO $pdo, ?string $nowDate = null): array {
    $cal     = siakad_resolve_tp_from_date($nowDate);
    $rowSek  = $pdo->query("SELECT * FROM siakad_sekolah ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $dbTp    = trim((string)($rowSek['tahun_pelajaran_aktif'] ?? '2026/2027'));
    $dbStart = 0;
    if (preg_match('/(\d{4})\s*\/\s*(\d{4})/', $dbTp, $m)) {
        $dbStart = (int)$m[1];
    }

    $rolledSchoolTp = false;
    $activeTp       = $dbTp;

    // 1. Jika tanggal kalender sudah masuk siklus Tahun Pelajaran baru (misal habis Juni 2027 -> 1 Juli 2027 = 2027/2028)
    if ($cal['start_year'] > $dbStart && $dbStart > 0) {
        $newTp  = $cal['tp'];
        $newSem = $cal['semester'];
        siakad_gsm_clone_tarif_to_tp($pdo, $dbTp, $newTp);
        if (!empty($rowSek['id'])) {
            $stUpd = $pdo->prepare("UPDATE siakad_sekolah SET tahun_pelajaran_aktif = :tp, semester_aktif = :sem WHERE id = :id");
            $stUpd->execute(['tp' => $newTp, 'sem' => $newSem, 'id' => (int)$rowSek['id']]);
        }
        $activeTp       = $newTp;
        $rolledSchoolTp = true;
    }

    // 2. Pastikan tagihan dari awal TP (Juli) s.d. bulan hari ini selalu terbit untuk seluruh siswa aktif
    $createdBills = siakad_gsm_provision_student_tp_bills($pdo, $activeTp, null, $cal['ym'], false);

    // 3. Cek siswa yang sudah lunas 12/12 bulan penuh di TP aktif -> otomatis buatkan awal TP berikutnya
    $stDone = $pdo->prepare("
        SELECT id_siswa
        FROM gsm_tagihan
        WHERE tahun_pelajaran = :tp AND status IN ('lunas', 'dibebaskan')
        GROUP BY id_siswa
        HAVING COUNT(DISTINCT CONCAT(tahun_tagihan, '-', bulan_angka)) >= 12
    ");
    $stDone->execute(['tp' => $activeTp]);
    $rolledStudents = [];
    $nextTpName     = siakad_next_tahun_pelajaran($activeTp);
    foreach ($stDone->fetchAll(PDO::FETCH_COLUMN) as $sidDone) {
        $resNext = siakad_gsm_auto_rollover_student_if_completed($pdo, (int)$sidDone, $activeTp, $nowDate);
        if ($resNext !== null) {
            $rolledStudents[] = (int)$sidDone;
        }
    }

    return [
        'active_tp'        => $activeTp,
        'calendar_tp'      => $cal['tp'],
        'rolled_school_tp' => $rolledSchoolTp,
        'created_bills'    => $createdBills,
        'rolled_students'  => $rolledStudents,
        'next_tp'          => $nextTpName,
    ];
}

/**
 * Ambil kontak orang tua utama dari siswa untuk notifikasi Gmail
 */
function siakad_get_primary_ortu(PDO $pdo, int $idSiswa): ?array {
    $st = $pdo->prepare("
        SELECT o.*
        FROM siakad_orang_tua_siswa r
        JOIN siakad_orang_tua o ON o.id = r.id_orang_tua
        WHERE r.id_siswa = :sid
        ORDER BY r.is_primary DESC, r.id ASC
        LIMIT 1
    ");
    $st->execute(['sid' => $idSiswa]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Buat Transaksi Online Payment Gateway untuk 1 tagihan GSM
 */
function siakad_pg_create_invoice(PDO $pdo, array $tagihan, array $siswa, ?array $ortu, string $channel = 'QRIS'): array {
    $cfg = siakad_pg_config($pdo);
    if (!$cfg['enabled']) {
        return ['success' => false, 'message' => 'Pembayaran online Payment Gateway sedang dinonaktifkan oleh sekolah.'];
    }
    if (in_array($tagihan['status'], ['lunas', 'dibebaskan'], true)) {
        return ['success' => false, 'message' => 'Tagihan bulan ini sudah berstatus lunas.'];
    }

    $provider   = $cfg['provider'] ?: 'midtrans';
    $mode       = $cfg['mode'] ?: 'sandbox';
    $amount     = (int)round((float)$tagihan['nominal_tagihan']);
    $orderId    = 'GSMGW-' . date('YmdHis') . '-' . (int)$tagihan['id'] . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $kodeTrx    = siakad_generate_gsm_kode('GSM');
    $expiredAt  = date('Y-m-d H:i:s', time() + 86400);
    $bulanLabel = siakad_bulan_indo((int)$tagihan['bulan_angka']) . ' ' . (int)$tagihan['tahun_tagihan'];
    $itemName   = 'Iuran GSM ' . $bulanLabel . ' - ' . $siswa['nama_lengkap'];
    $custEmail  = trim((string)($ortu['email_gmail'] ?? $siswa['gmail'] ?? 'orangtua@ilmuna.my.id'));
    $custName   = trim((string)($ortu['nama_ayah'] ?? $ortu['nama_ibu'] ?? $ortu['nama_wali'] ?? ('Wali ' . $siswa['nama_lengkap'])));
    $custPhone  = trim((string)($ortu['no_hp_ayah'] ?? $ortu['no_hp_ibu'] ?? $siswa['no_hp'] ?? '081200000000'));

    $chUpper = strtoupper(trim($channel));
    if (in_array($chUpper, ['QRIS'], true)) {
        $metodeEnum = 'QRIS';
    } elseif (strpos($chUpper, 'VA') !== false || in_array($chUpper, ['VIRTUAL ACCOUNT', 'BCA', 'BNI', 'BRI', 'MANDIRI', 'PERMATA', 'CIMB'], true)) {
        $metodeEnum = 'Virtual Account';
    } elseif (in_array($chUpper, ['E-WALLET', 'EWALLET', 'GOPAY', 'SHOPEEPAY', 'DANA', 'OVO'], true)) {
        $metodeEnum = 'E-Wallet';
    } else {
        $metodeEnum = 'Payment Gateway';
    }

    $paymentUrl  = '';
    $gatewayRef  = '';
    $rawResponse = null;
    $isSimulated = false;

    // Jika kredensial live/sandbox provider diisi, panggil API resmi provider
    if ($cfg['server_key'] !== '' && function_exists('curl_init')) {
        if ($provider === 'midtrans') {
            $endpoint = ($mode === 'production')
                ? 'https://api.midtrans.com/v2/charge'
                : 'https://api.sandbox.midtrans.com/v2/charge';

            $chargePayload = [
                'transaction_details' => ['order_id' => $orderId, 'gross_amount' => $amount],
                'item_details'        => [['id' => $tagihan['kode_tagihan'], 'price' => $amount, 'quantity' => 1, 'name' => substr($itemName, 0, 50)]],
                'customer_details'    => ['first_name' => $custName, 'email' => $custEmail, 'phone' => $custPhone],
            ];

            if ($chUpper === 'VA_BCA' || $chUpper === 'BCA') {
                $chargePayload['payment_type']  = 'bank_transfer';
                $chargePayload['bank_transfer'] = ['bank' => 'bca'];
            } elseif ($chUpper === 'VA_BNI' || $chUpper === 'BNI') {
                $chargePayload['payment_type']  = 'bank_transfer';
                $chargePayload['bank_transfer'] = ['bank' => 'bni'];
            } elseif ($chUpper === 'VA_BRI' || $chUpper === 'BRI' || $chUpper === 'VIRTUAL ACCOUNT') {
                $chargePayload['payment_type']  = 'bank_transfer';
                $chargePayload['bank_transfer'] = ['bank' => 'bri'];
            } elseif ($chUpper === 'VA_PERMATA' || $chUpper === 'PERMATA') {
                $chargePayload['payment_type']  = 'bank_transfer';
                $chargePayload['bank_transfer'] = ['bank' => 'permata'];
            } elseif ($chUpper === 'VA_CIMB' || $chUpper === 'CIMB') {
                $chargePayload['payment_type']  = 'bank_transfer';
                $chargePayload['bank_transfer'] = ['bank' => 'cimb'];
            } elseif ($chUpper === 'VA_MANDIRI' || $chUpper === 'MANDIRI') {
                $chargePayload['payment_type'] = 'echannel';
                $chargePayload['echannel']     = ['bill_info1' => 'Pembayaran GSM', 'bill_info2' => substr($bulanLabel, 0, 30)];
            } elseif ($chUpper === 'GOPAY' || $chUpper === 'E-WALLET' || $chUpper === 'EWALLET') {
                $chargePayload['payment_type'] = 'gopay';
                $chargePayload['gopay']        = ['enable_callback' => true, 'callback_url' => BASE_URL . '/dashboard/orang-tua?pg_finish=1'];
            } elseif ($chUpper === 'SHOPEEPAY') {
                $chargePayload['payment_type'] = 'shopeepay';
                $chargePayload['shopeepay']    = ['callback_url' => BASE_URL . '/dashboard/orang-tua?pg_finish=1'];
            } else {
                $chargePayload['payment_type'] = 'qris';
                $chargePayload['qris']         = ['acquirer' => 'gopay'];
            }

            $body = json_encode($chargePayload);
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HTTPHEADER     => [
                    'Accept: application/json',
                    'Content-Type: application/json',
                    'Authorization: Basic ' . base64_encode($cfg['server_key'] . ':'),
                ],
            ]);
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $dec = is_string($res) ? json_decode($res, true) : null;
            $midCode = (string)($dec['status_code'] ?? '');
            if ($code >= 200 && $code < 300 && is_array($dec) && in_array($midCode, ['200', '201'], true)) {
                $paymentUrl  = BASE_URL . '/api/payment-checkout.php?sim_order=' . urlencode($orderId);
                $rawResponse = $dec;
                if (!empty($dec['va_numbers'][0]['va_number'])) {
                    $gatewayRef = (string)$dec['va_numbers'][0]['va_number'];
                } elseif (!empty($dec['permata_va_number'])) {
                    $gatewayRef = (string)$dec['permata_va_number'];
                } elseif (!empty($dec['bill_key'])) {
                    $gatewayRef = (string)(($dec['biller_code'] ?? '') . '-' . $dec['bill_key']);
                } else {
                    $gatewayRef = (string)($dec['transaction_id'] ?? $orderId);
                }
                if (!empty($dec['expiry_time'])) {
                    $tsExp = strtotime((string)$dec['expiry_time']);
                    if ($tsExp !== false) {
                        $expiredAt = date('Y-m-d H:i:s', $tsExp);
                    }
                }
            } else {
                $errMsg = is_array($dec) && !empty($dec['status_message'])
                    ? (string)$dec['status_message']
                    : ('Gagal menghubungi Midtrans Core API (HTTP ' . $code . ')');
                return ['success' => false, 'message' => 'Midtrans: ' . $errMsg];
            }
        } elseif ($provider === 'xendit') {
            $body = json_encode([
                'external_id'          => $orderId,
                'amount'               => $amount,
                'payer_email'          => $custEmail,
                'description'          => $itemName,
                'success_redirect_url' => BASE_URL . '/dashboard/orang-tua?pg_finish=1',
            ]);
            $ch = curl_init('https://api.xendit.co/v2/invoices');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Authorization: Basic ' . base64_encode($cfg['server_key'] . ':'),
                ],
            ]);
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $dec = is_string($res) ? json_decode($res, true) : null;
            if ($code >= 200 && $code < 300 && !empty($dec['invoice_url'])) {
                $paymentUrl  = (string)$dec['invoice_url'];
                $gatewayRef  = (string)($dec['id'] ?? $orderId);
                $rawResponse = $dec;
            }
        } elseif ($provider === 'tripay') {
            $endpoint = ($mode === 'production')
                ? 'https://tripay.co.id/api/transaction/create'
                : 'https://tripay.co.id/api-sandbox/transaction/create';
            $sig = hash_hmac('sha256', $cfg['merchant_id'] . $orderId . $amount, $cfg['webhook_secret'] ?: $cfg['client_key']);
            $post = [
                'method'         => ($channel === 'QRIS' ? 'QRIS' : 'BRIVA'),
                'merchant_ref'   => $orderId,
                'amount'         => $amount,
                'customer_name'  => $custName,
                'customer_email' => $custEmail,
                'customer_phone' => $custPhone,
                'order_items'    => [['name' => $itemName, 'price' => $amount, 'quantity' => 1]],
                'return_url'     => BASE_URL . '/dashboard/orang-tua?pg_finish=1',
                'signature'      => $sig,
            ];
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query($post),
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $cfg['server_key']],
            ]);
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $dec = is_string($res) ? json_decode($res, true) : null;
            if ($code >= 200 && $code < 300 && !empty($dec['data']['checkout_url'])) {
                $paymentUrl  = (string)$dec['data']['checkout_url'];
                $gatewayRef  = (string)($dec['data']['reference'] ?? $orderId);
                $rawResponse = $dec;
            }
        } elseif ($provider === 'duitku') {
            $endpoint = ($mode === 'production')
                ? 'https://passport.duitku.com/webapi/api/merchant/v2/inquiry'
                : 'https://sandbox.duitku.com/webapi/api/merchant/v2/inquiry';
            $sig = md5($cfg['merchant_id'] . $orderId . $amount . $cfg['server_key']);
            $body = json_encode([
                'merchantCode'    => $cfg['merchant_id'],
                'paymentAmount'   => $amount,
                'paymentMethod'   => ($channel === 'QRIS' ? 'SP' : 'VA'),
                'merchantOrderId' => $orderId,
                'productDetails'  => $itemName,
                'email'           => $custEmail,
                'callbackUrl'     => BASE_URL . '/api/payment-webhook.php',
                'returnUrl'       => BASE_URL . '/dashboard/orang-tua?pg_finish=1',
                'signature'       => $sig,
            ]);
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            ]);
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $dec = is_string($res) ? json_decode($res, true) : null;
            if ($code >= 200 && $code < 300 && !empty($dec['paymentUrl'])) {
                $paymentUrl  = (string)$dec['paymentUrl'];
                $gatewayRef  = (string)($dec['reference'] ?? $orderId);
                $rawResponse = $dec;
            }
        }
    }

    // Fallback Sandbox Simulator Interaktif (agar 100% bisa diuji end-to-end di local/sandbox)
    if ($paymentUrl === '') {
        if ($mode === 'production' && $cfg['server_key'] === '') {
            return ['success' => false, 'message' => 'Server Key Payment Gateway mode Production belum diatur oleh Administrator.'];
        }
        $isSimulated = true;
        $gatewayRef  = 'SIM-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 10));
        $paymentUrl  = BASE_URL . '/api/payment-checkout.php?sim_order=' . urlencode($orderId);
        $rawResponse = ['simulator' => true, 'provider' => $provider, 'channel' => $channel];
    }

    // Simpan transaksi ke gsm_pembayaran & tandai tagihan menunggu_verifikasi
    $stIns = $pdo->prepare("
        INSERT INTO gsm_pembayaran
        (kode_transaksi, id_tagihan, id_siswa, nominal_bayar, metode_bayar, gateway_provider, gateway_order_id, gateway_reference, gateway_payment_url, gateway_status, gateway_payload_json, expired_at, nama_pengirim, status_verifikasi)
        VALUES
        (:ktrx, :tid, :sid, :nom, :met, :prov, :oid, :gref, :purl, 'pending', :pjson, :exp, :pengirim, 'pending')
    ");
    $stIns->execute([
        'ktrx'     => $kodeTrx,
        'tid'      => (int)$tagihan['id'],
        'sid'      => (int)$siswa['id'],
        'nom'      => $amount,
        'met'      => $metodeEnum,
        'prov'     => $provider,
        'oid'      => $orderId,
        'gref'     => $gatewayRef,
        'purl'     => $paymentUrl,
        'pjson'    => json_encode($rawResponse, JSON_UNESCAPED_UNICODE),
        'exp'      => $expiredAt,
        'pengirim' => $custName,
    ]);
    $payId = (int)$pdo->lastInsertId();

    $pdo->prepare("UPDATE gsm_tagihan SET status = 'menunggu_verifikasi' WHERE id = :tid AND status IN ('belum_bayar','ditolak')")
        ->execute(['tid' => (int)$tagihan['id']]);

    return [
        'success'         => true,
        'payment_id'      => $payId,
        'kode_transaksi'  => $kodeTrx,
        'order_id'        => $orderId,
        'provider'        => $provider,
        'mode'            => $mode,
        'is_simulated'    => $isSimulated,
        'payment_url'     => $paymentUrl,
        'expired_at'      => $expiredAt,
        'nominal'         => $amount,
    ];
}

/**
 * Verifikasi tanda tangan kriptografis Webhook Payment Gateway
 */
function siakad_pg_verify_webhook(PDO $pdo, string $provider, string $rawBody, array $headers, array $payload): bool {
    $cfg = siakad_pg_config($pdo);
    $provider = strtolower(trim($provider));

    // Mode Sandbox Simulator internal (ditandatangani HMAC-SHA256 menggunakan APP_KEY)
    if (!empty($payload['simulator_sig'])) {
        $expected = hash_hmac('sha256', ($payload['order_id'] ?? '') . '|' . ($payload['status'] ?? ''), APP_KEY);
        return hash_equals($expected, (string)$payload['simulator_sig']);
    }

    if ($provider === 'midtrans') {
        $orderId    = (string)($payload['order_id'] ?? '');
        $statusCode = (string)($payload['status_code'] ?? '');
        $grossAmt   = (string)($payload['gross_amount'] ?? '');
        $sigKey     = (string)($payload['signature_key'] ?? '');
        if ($cfg['server_key'] === '' || $sigKey === '') return false;
        $expected = hash('sha512', $orderId . $statusCode . $grossAmt . $cfg['server_key']);
        return hash_equals($expected, $sigKey);
    }

    if ($provider === 'xendit') {
        $cbToken = $headers['x-callback-token'] ?? '';
        $secret  = $cfg['webhook_secret'] ?: $cfg['server_key'];
        return $secret !== '' && hash_equals($secret, $cbToken);
    }

    if ($provider === 'tripay') {
        $cbSig  = $headers['x-callback-signature'] ?? '';
        $secret = $cfg['webhook_secret'] ?: $cfg['client_key'];
        if ($secret === '' || $cbSig === '') return false;
        return hash_equals(hash_hmac('sha256', $rawBody, $secret), $cbSig);
    }

    if ($provider === 'duitku') {
        $sig = (string)($payload['signature'] ?? '');
        $expected = md5(($payload['merchantCode'] ?? '') . ($payload['amount'] ?? '') . ($payload['merchantOrderId'] ?? '') . $cfg['server_key']);
        return $cfg['server_key'] !== '' && hash_equals($expected, $sig);
    }

    return false;
}

/**
 * Tarik & verifikasi status transaksi langsung dari Midtrans Status API (/v2/{order_id}/status)
 * Berguna untuk fallback sinkronisasi instan saat callback finish (?pg_finish=1) terutama di localhost.
 */
function siakad_pg_sync_midtrans_status(PDO $pdo, string $orderId): array {
    $cfg = siakad_pg_config($pdo);
    if ($cfg['provider'] !== 'midtrans' || $cfg['server_key'] === '' || !function_exists('curl_init')) {
        return ['success' => false, 'message' => 'Midtrans Server Key belum dikonfigurasi.'];
    }

    $stPay = $pdo->prepare("SELECT * FROM gsm_pembayaran WHERE gateway_order_id = :oid LIMIT 1");
    $stPay->execute(['oid' => $orderId]);
    $pay = $stPay->fetch(PDO::FETCH_ASSOC);
    if (!$pay) {
        return ['success' => false, 'message' => 'Transaksi tidak ditemukan.'];
    }
    if ($pay['status_verifikasi'] === 'verified') {
        return ['success' => true, 'settled' => true, 'status' => 'settlement', 'message' => 'Sudah lunas.'];
    }

    $apiBase = ($cfg['mode'] === 'production')
        ? 'https://api.midtrans.com/v2/'
        : 'https://api.sandbox.midtrans.com/v2/';
    $ch = curl_init($apiBase . rawurlencode($orderId) . '/status');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($cfg['server_key'] . ':'),
        ],
    ]);
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $dec = is_string($res) ? json_decode($res, true) : null;
    if ($code < 200 || $code >= 300 || !is_array($dec)) {
        return ['success' => false, 'http_code' => $code, 'message' => (string)($dec['status_message'] ?? 'Status belum tersedia di Midtrans.')];
    }

    $rawStatus = strtolower(trim((string)($dec['transaction_status'] ?? '')));
    if (in_array($rawStatus, ['settlement', 'capture'], true)) {
        $settle = siakad_gsm_settle_payment($pdo, (int)$pay['id_tagihan'], [
            'id_pembayaran'        => (int)$pay['id'],
            'metode_bayar'         => $pay['metode_bayar'] ?: 'Payment Gateway',
            'gateway_provider'     => 'midtrans',
            'gateway_status'       => $rawStatus,
            'gateway_reference'    => (string)($dec['transaction_id'] ?? $pay['gateway_reference']),
            'gateway_payload_json' => $dec,
            'verified_by_user_id'  => null,
            'verified_by_name'     => 'Midtrans Snap Verify',
            'catatan'              => 'Pelunasan terverifikasi via Midtrans (' . ($dec['payment_type'] ?? $rawStatus) . ')',
            'send_email'           => true,
        ]);
        $settle['settled'] = !empty($settle['success']);
        $settle['status']  = $rawStatus;
        return $settle;
    }

    if (in_array($rawStatus, ['expire', 'cancel', 'deny', 'failure'], true)) {
        $pdo->prepare("UPDATE gsm_pembayaran SET status_verifikasi = 'expired', gateway_status = :gst, gateway_payload_json = :gjson WHERE id = :pid")
            ->execute(['gst' => $rawStatus, 'gjson' => json_encode($dec), 'pid' => (int)$pay['id']]);
        $pdo->prepare("UPDATE gsm_tagihan SET status = 'belum_bayar' WHERE id = :tid AND status = 'menunggu_verifikasi'")
            ->execute(['tid' => (int)$pay['id_tagihan']]);
        return ['success' => true, 'settled' => false, 'status' => $rawStatus, 'message' => 'Transaksi kadaluarsa/dibatalkan.'];
    }

    $pdo->prepare("UPDATE gsm_pembayaran SET gateway_status = :gst, gateway_payload_json = :gjson WHERE id = :pid")
        ->execute(['gst' => $rawStatus ?: 'pending', 'gjson' => json_encode($dec), 'pid' => (int)$pay['id']]);
    return ['success' => true, 'settled' => false, 'status' => $rawStatus ?: 'pending', 'message' => 'Menunggu pembayaran diselesaikan.'];
}

/**
 * Atomic Settlement GSM (Cash/Tunai di Sekolah, Approve Bukti Transfer, maupun Auto-Webhook Payment Gateway)
 * Menjamin idempotency, update saldo berjalan gsm_mutasi_kas, dan trigger Gmail otomatis!
 */
function siakad_gsm_settle_payment(PDO $pdo, int $idTagihan, array $opts = []): array {
    $metode        = (string)($opts['metode_bayar'] ?? 'Tunai');
    $provider      = (string)($opts['gateway_provider'] ?? 'cash');
    $verifiedByUid = isset($opts['verified_by_user_id']) ? (int)$opts['verified_by_user_id'] : null;
    $verifiedName  = (string)($opts['verified_by_name'] ?? 'Administrator');
    $catatan       = (string)($opts['catatan'] ?? 'Pembayaran GSM lunas');
    $paymentId     = !empty($opts['id_pembayaran']) ? (int)$opts['id_pembayaran'] : 0;
    $gatewayStatus = (string)($opts['gateway_status'] ?? 'paid');
    $gatewayRef    = (string)($opts['gateway_reference'] ?? '');
    $gatewayJson   = $opts['gateway_payload_json'] ?? null;
    $sendEmail     = !isset($opts['send_email']) || !empty($opts['send_email']);

    $allowedMetode = ['Tunai', 'Payment Gateway', 'QRIS', 'Virtual Account', 'E-Wallet', 'Transfer Bank'];
    if (!in_array($metode, $allowedMetode, true)) {
        $metode = 'Tunai';
    }

    try {
        $pdo->beginTransaction();

        // Lock baris tagihan (Idempotency)
        $stTag = $pdo->prepare("
            SELECT t.*, s.nama_lengkap, s.nis, s.nisn, s.gmail AS siswa_gmail, k.nama_kelas
            FROM gsm_tagihan t
            JOIN siakad_siswa s ON s.id = t.id_siswa
            LEFT JOIN siakad_kelas k ON k.id = t.id_kelas
            WHERE t.id = :tid
            FOR UPDATE
        ");
        $stTag->execute(['tid' => $idTagihan]);
        $tag = $stTag->fetch(PDO::FETCH_ASSOC);

        if (!$tag) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Data tagihan GSM tidak ditemukan.'];
        }
        if ($tag['status'] === 'lunas') {
            $pdo->rollBack();
            return ['success' => true, 'already_settled' => true, 'message' => 'Tagihan ini sudah tercatat lunas sebelumnya.'];
        }

        $nominal = isset($opts['nominal_bayar']) && (float)$opts['nominal_bayar'] > 0
            ? (float)$opts['nominal_bayar']
            : (float)$tag['nominal_tagihan'];
        $now = date('Y-m-d H:i:s');

        // 1. Update / Insert gsm_pembayaran
        if ($paymentId > 0) {
            $stP = $pdo->prepare("
                UPDATE gsm_pembayaran
                SET status_verifikasi = 'verified',
                    gateway_status = :gst,
                    gateway_reference = COALESCE(NULLIF(:gref, ''), gateway_reference),
                    gateway_payload_json = COALESCE(:gjson, gateway_payload_json),
                    catatan_verifikasi = :cat,
                    verified_by_user_id = :vuid,
                    verified_at = :vat
                WHERE id = :pid
            ");
            $stP->execute([
                'gst'   => $gatewayStatus,
                'gref'  => $gatewayRef,
                'gjson' => $gatewayJson !== null ? (is_string($gatewayJson) ? $gatewayJson : json_encode($gatewayJson)) : null,
                'cat'   => $catatan,
                'vuid'  => $verifiedByUid ?: null,
                'vat'   => $now,
                'pid'   => $paymentId,
            ]);
            $stKode = $pdo->prepare("SELECT kode_transaksi FROM gsm_pembayaran WHERE id = :pid");
            $stKode->execute(['pid' => $paymentId]);
            $kodeTrx = (string)$stKode->fetchColumn();
        } else {
            $kodeTrx = siakad_generate_gsm_kode('GSM');
            $stIns = $pdo->prepare("
                INSERT INTO gsm_pembayaran
                (kode_transaksi, id_tagihan, id_siswa, nominal_bayar, metode_bayar, gateway_provider, gateway_status, nama_pengirim, tanggal_bayar, status_verifikasi, catatan_verifikasi, verified_by_user_id, verified_at)
                VALUES
                (:ktrx, :tid, :sid, :nom, :met, :prov, 'paid', :peng, :tgl, 'verified', :cat, :vuid, :vat)
            ");
            $stIns->execute([
                'ktrx' => $kodeTrx,
                'tid'  => $idTagihan,
                'sid'  => (int)$tag['id_siswa'],
                'nom'  => $nominal,
                'met'  => $metode,
                'prov' => $provider,
                'peng' => (string)($opts['nama_pengirim'] ?? $tag['nama_lengkap']),
                'tgl'  => $now,
                'cat'  => $catatan,
                'vuid' => $verifiedByUid ?: null,
                'vat'  => $now,
            ]);
            $paymentId = (int)$pdo->lastInsertId();
        }

        // 2. Tandai tagihan LUNAS
        $pdo->prepare("UPDATE gsm_tagihan SET status = 'lunas', lunas_at = :lat WHERE id = :tid")
            ->execute(['lat' => $now, 'tid' => $idTagihan]);

        // 3. Catat ke Buku Mutasi Kas GSM dengan saldo berjalan
        $lastSaldo = (float)$pdo->query("SELECT COALESCE(saldo_setelah, 0) FROM gsm_mutasi_kas ORDER BY id DESC LIMIT 1 FOR UPDATE")->fetchColumn();
        $saldoBaru = $lastSaldo + $nominal;
        $bulanLabel = siakad_bulan_indo((int)$tag['bulan_angka']) . ' ' . (int)$tag['tahun_tagihan'];
        $ketMutasi  = 'GSM ' . $bulanLabel . ' - ' . $tag['nama_lengkap'] . ' (' . ($tag['nama_kelas'] ?: '-') . ') [' . $metode . ']';

        $stMut = $pdo->prepare("
            INSERT INTO gsm_mutasi_kas
            (kode_mutasi, id_pembayaran, jenis, nominal, saldo_setelah, keterangan, dicatat_oleh, tanggal_mutasi)
            VALUES (:kmut, :pid, 'masuk', :nom, :saldo, :ket, :oleh, :tgl)
        ");
        $stMut->execute([
            'kmut'  => $kodeTrx,
            'pid'   => $paymentId,
            'nom'   => $nominal,
            'saldo' => $saldoBaru,
            'ket'   => substr($ketMutasi, 0, 255),
            'oleh'  => $verifiedName,
            'tgl'   => $now,
        ]);

        // Hitung sisa bulan belum lunas siswa s.d. bulan hari ini (bukan 1 tahun penuh ke depan)
        $curYm = ((int)date('Y') * 100) + (int)date('n');
        $stSisa = $pdo->prepare("
            SELECT COUNT(*) FROM gsm_tagihan
            WHERE id_siswa = :sid
              AND tahun_pelajaran = :tp
              AND ((tahun_tagihan * 100) + bulan_angka) <= :cur_ym
              AND status NOT IN ('lunas','dibebaskan')
        ");
        $stSisa->execute([
            'sid'    => (int)$tag['id_siswa'],
            'tp'     => (string)$tag['tahun_pelajaran'],
            'cur_ym' => $curYm,
        ]);
        $sisaBulan = (int)$stSisa->fetchColumn();

        $pdo->commit();

        // Cek apakah pembayaran ini menyelesaikan 12 bulan (1 tahun penuh) -> otomatis buatkan tagihan awal TP berikutnya!
        $rolledNextTp = siakad_gsm_auto_rollover_student_if_completed($pdo, (int)$tag['id_siswa'], (string)$tag['tahun_pelajaran']);

        // 4. Kirim Email Bukti Mutasi ke Gmail Orang Tua (non-blocking terhadap transaksi DB)
        $mailRes = null;
        if ($sendEmail) {
            $ortu = siakad_get_primary_ortu($pdo, (int)$tag['id_siswa']);
            $targetEmail = trim((string)($ortu['email_gmail'] ?? $tag['siswa_gmail'] ?? ''));
            $namaOrtu    = trim((string)($ortu['nama_ayah'] ?? $ortu['nama_ibu'] ?? $ortu['nama_wali'] ?? 'Orang Tua / Wali'));
            if ($targetEmail !== '' && filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                $mailRes = siakad_send_gsm_paid_email($pdo, [
                    'id_tagihan'       => $idTagihan,
                    'id_pembayaran'    => $paymentId,
                    'id_siswa'         => (int)$tag['id_siswa'],
                    'nis'              => $tag['nis'] ?? '-',
                    'nisn'             => $tag['nisn'] ?? '-',
                    'tahun_pelajaran'  => $tag['tahun_pelajaran'] ?? '',
                    'email_tujuan'     => $targetEmail,
                    'nama_ortu'        => $namaOrtu,
                    'kode_mutasi'      => $kodeTrx,
                    'nama_siswa'       => $tag['nama_lengkap'],
                    'nama_kelas'       => $tag['nama_kelas'] ?: '-',
                    'bulan_label'      => $bulanLabel,
                    'nominal_bayar'    => $nominal,
                    'metode_bayar'     => $metode,
                    'gateway_provider' => $provider,
                    'verified_by'      => $verifiedName,
                    'verified_at'      => $now,
                    'sisa_belum_lunas' => $sisaBulan,
                ]);
            }
        }

        return [
            'success'        => true,
            'kode_mutasi'    => $kodeTrx,
            'id_pembayaran'  => $paymentId,
            'saldo_setelah'  => $saldoBaru,
            'mail_sent'      => !empty($mailRes['success']),
            'mail_channel'   => $mailRes['channel'] ?? 'skipped',
            'rolled_next_tp' => $rolledNextTp,
            'message'        => 'Pembayaran GSM berhasil dilunaskan (' . $kodeTrx . ').'
                . ($rolledNextTp ? " Seluruh 12 bulan TP {$tag['tahun_pelajaran']} telah LUNAS 100% — tagihan awal TP {$rolledNextTp} otomatis disiapkan." : ''),
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['success' => false, 'message' => 'Gagal memproses pelunasan GSM: ' . $e->getMessage()];
    }
}
