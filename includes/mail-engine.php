<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — MESIN NOTIFIKASI GMAIL OTOMATIS (GOOGLE RELAY + SMTP FALLBACK)
 * ==============================================================================
 * Layer 1 : Google Apps Script HTTPS Relay (Port 443, HMAC-SHA256 + Nonce)
 * Layer 2 : SMTP SSL cPanel (mail.ilmuna.my.id:465) & TLS (587) Fallback
 * 4 Template HTML Lumina Gold:
 *   1. reminder_h3        (Pengingat H-3 Jatuh Tempo — Multi-Anak dalam 1 Email)
 *   2. reminder_due       (Pengingat Hari Jatuh Tempo / Tunggakan)
 *   3. payment_verified   (Konfirmasi Lunas & Bukti Mutasi Real-Time)
 *   4. payment_rejected   (Pemberitahuan Bukti Transfer Perlu Diperbaiki)
 * ==============================================================================
 */

if (!defined('BASE_PATH')) {
    require_once __DIR__ . '/../config.php';
}
require_once BASE_PATH . '/includes/pdf-engine.php';

function siakad_mail_build_relay_auth(string $action, string $to = '', string $subject = ''): array {
    $token      = defined('ILMUNA_GOOGLE_RELAY_TOKEN') ? trim((string)ILMUNA_GOOGLE_RELAY_TOKEN) : '';
    $publicKey  = defined('ILMUNA_GOOGLE_RELAY_PUBLIC_KEY') ? trim((string)ILMUNA_GOOGLE_RELAY_PUBLIC_KEY) : '';
    $privateKey = defined('ILMUNA_GOOGLE_RELAY_PRIVATE_KEY') ? trim((string)ILMUNA_GOOGLE_RELAY_PRIVATE_KEY) : '';
    $ts         = (string)time();
    $nonce      = bin2hex(random_bytes(16));
    $bodyHash   = hash('sha256', strtolower($action) . '|' . trim($to) . '|' . trim($subject) . '|');
    $canonical  = $publicKey . '|' . $token . '|' . $ts . '|' . $nonce . '|' . $bodyHash;
    $signature  = hash_hmac('sha256', $canonical, $privateKey);

    return [
        'action'     => strtolower($action),
        'token'      => $token,
        'public_key' => $publicKey,
        'timestamp'  => $ts,
        'nonce'      => $nonce,
        'body_hash'  => $bodyHash,
        'signature'  => $signature,
    ];
}

function siakad_mail_send_via_relay(string $to, string $subject, string $htmlBody, string $fromName = 'Ilmuna SIAKAD', array $attachments = []): array {
    $relayUrl = defined('ILMUNA_GOOGLE_RELAY_URL') ? trim((string)ILMUNA_GOOGLE_RELAY_URL) : '';
    if ($relayUrl === '') {
        return ['success' => false, 'channel' => 'failed', 'message' => 'URL Google Relay belum dikonfigurasi.'];
    }

    $auth = siakad_mail_build_relay_auth('send_email', $to, $subject);
    $payload = array_merge($auth, [
        'to'        => $to,
        'subject'   => $subject,
        'html'      => $htmlBody,
        'from_name' => $fromName,
    ]);

    // Kirim lampiran file resmi (Kuitansi PDF & Bukti Mutasi PDF — TANPA lampiran logo!)
    if (!empty($attachments)) {
        $relayAtts = [];
        foreach ($attachments as $att) {
            if (!is_array($att)) continue;
            $b64 = '';
            if (!empty($att['contentBase64'])) {
                $b64 = (string)$att['contentBase64'];
            } elseif (!empty($att['bytes'])) {
                $b64 = base64_encode((string)$att['bytes']);
            }
            if ($b64 === '') continue;
            $relayAtts[] = [
                'filename'      => (string)($att['filename'] ?? 'lampiran.pdf'),
                'mimeType'      => (string)($att['mimeType'] ?? 'application/pdf'),
                'contentBase64' => $b64,
            ];
        }
        if (!empty($relayAtts)) {
            $payload['attachments'] = $relayAtts;
        }
    }

    $jsonStr = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if ($jsonStr === false) {
        return ['success' => false, 'channel' => 'failed', 'message' => 'Gagal encode JSON Google Relay.'];
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($relayUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $jsonStr,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=utf-8'],
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $res  = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($code >= 200 && $code < 400 && is_string($res) && $res !== '') {
            $decoded = json_decode($res, true);
            if (is_array($decoded) && !empty($decoded['success'])) {
                return ['success' => true, 'channel' => 'google_relay', 'message' => (string)($decoded['message'] ?? 'Terkirim via Google Relay.')];
            }
            return ['success' => false, 'channel' => 'failed', 'message' => (string)($decoded['message'] ?? ('Google Relay HTTP ' . $code))];
        }
        return ['success' => false, 'channel' => 'failed', 'message' => 'Google Relay error: ' . ($err ?: 'HTTP ' . $code)];
    }

    return ['success' => false, 'channel' => 'failed', 'message' => 'Ekstensi cURL tidak tersedia untuk Google Relay.'];
}

function siakad_mail_send_via_smtp(string $to, string $subject, string $htmlBody, string $fromName = 'Ilmuna SIAKAD', ?int $portOverride = null, ?string $secureOverride = null, array $attachments = []): array {
    $host   = defined('ILMUNA_SMTP_HOST') ? ILMUNA_SMTP_HOST : 'mail.ilmuna.my.id';
    $port   = $portOverride ?? (defined('ILMUNA_SMTP_PORT') ? (int)ILMUNA_SMTP_PORT : 465);
    $secure = $secureOverride ?? (defined('ILMUNA_SMTP_SECURE') ? strtolower(ILMUNA_SMTP_SECURE) : 'ssl');
    $user   = defined('ILMUNA_SMTP_USER') ? ILMUNA_SMTP_USER : 'noreply@ilmuna.my.id';
    $pass   = defined('ILMUNA_SMTP_PASS') ? ILMUNA_SMTP_PASS : '';
    $from   = defined('ILMUNA_SMTP_FROM') ? ILMUNA_SMTP_FROM : $user;

    $target = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
    $errno = 0; $errstr = '';
    $sock = @stream_socket_client($target, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) {
        return ['success' => false, 'channel' => 'failed', 'message' => "SMTP socket gagal ($host:$port): $errstr ($errno)"];
    }
    stream_set_timeout($sock, 12);

    $read = function () use ($sock) {
        $d = '';
        while (!feof($sock)) {
            $l = fgets($sock, 1024);
            $d .= $l;
            if (!$l || substr($l, 3, 1) === ' ') break;
        }
        return trim($d);
    };
    $cmd = function (string $c) use ($sock, $read) {
        fputs($sock, $c . "\r\n");
        return $read();
    };

    if (substr($read(), 0, 3) !== '220') {
        fclose($sock);
        return ['success' => false, 'channel' => 'failed', 'message' => 'Banner SMTP tidak valid.'];
    }
    $srv = $_SERVER['SERVER_NAME'] ?? 'siakad.ilmuna.my.id';
    $cmd('EHLO ' . $srv);

    if ($secure === 'tls') {
        if (substr($cmd('STARTTLS'), 0, 3) !== '220') {
            fclose($sock);
            return ['success' => false, 'channel' => 'failed', 'message' => 'STARTTLS ditolak.'];
        }
        $method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) $method |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        if (!@stream_socket_enable_crypto($sock, true, $method)) {
            fclose($sock);
            return ['success' => false, 'channel' => 'failed', 'message' => 'Negosiasi TLS gagal.'];
        }
        $cmd('EHLO ' . $srv);
    }

    if ($user !== '' && $pass !== '') {
        if (substr($cmd('AUTH LOGIN'), 0, 3) !== '334' ||
            substr($cmd(base64_encode($user)), 0, 3) !== '334' ||
            substr($cmd(base64_encode($pass)), 0, 3) !== '235') {
            fclose($sock);
            return ['success' => false, 'channel' => 'failed', 'message' => 'Autentikasi SMTP ditolak.'];
        }
    }

    if (substr($cmd('MAIL FROM:<' . $from . '>'), 0, 3) !== '250') {
        fclose($sock);
        return ['success' => false, 'channel' => 'failed', 'message' => 'MAIL FROM ditolak.'];
    }
    $rcpt = $cmd('RCPT TO:<' . $to . '>');
    if (substr($rcpt, 0, 3) !== '250' && substr($rcpt, 0, 3) !== '251') {
        fclose($sock);
        return ['success' => false, 'channel' => 'failed', 'message' => 'RCPT TO ditolak: ' . $rcpt];
    }
    if (substr($cmd('DATA'), 0, 3) !== '354') {
        fclose($sock);
        return ['success' => false, 'channel' => 'failed', 'message' => 'DATA ditolak.'];
    }

    $encFrom = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
    $encSubj = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    $validAtts = [];
    foreach ($attachments as $att) {
        if (!is_array($att)) continue;
        $rawBytes = '';
        if (!empty($att['bytes'])) {
            $rawBytes = (string)$att['bytes'];
        } elseif (!empty($att['contentBase64'])) {
            $dec = base64_decode((string)$att['contentBase64'], true);
            if ($dec !== false) $rawBytes = $dec;
        }
        if ($rawBytes === '') continue;
        $validAtts[] = [
            'filename' => (string)($att['filename'] ?? 'lampiran.pdf'),
            'mimeType' => (string)($att['mimeType'] ?? 'application/pdf'),
            'bytes'    => $rawBytes,
        ];
    }

    if (!empty($validAtts)) {
        $boundary = '----=_Siakad_Mixed_' . bin2hex(random_bytes(12));
        $headers = implode("\r\n", [
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
            'From: ' . $encFrom . ' <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . $encSubj,
            'Date: ' . date('r'),
            'X-Mailer: Ilmuna-SIAKAD-Mail/1.1',
        ]);

        $parts = [];
        $parts[] = '--' . $boundary . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . rtrim(chunk_split(base64_encode($htmlBody), 76, "\r\n"));

        foreach ($validAtts as $va) {
            $safeName = str_replace(['"', "\r", "\n"], '', $va['filename']);
            $parts[] = '--' . $boundary . "\r\n"
                . 'Content-Type: ' . $va['mimeType'] . '; name="' . $safeName . "\"\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . 'Content-Disposition: attachment; filename="' . $safeName . "\"\r\n\r\n"
                . rtrim(chunk_split(base64_encode($va['bytes']), 76, "\r\n"));
        }
        $bodyPayload = implode("\r\n", $parts) . "\r\n--" . $boundary . "--";
    } else {
        $headers = implode("\r\n", [
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'From: ' . $encFrom . ' <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . $encSubj,
            'Date: ' . date('r'),
            'X-Mailer: Ilmuna-SIAKAD-Mail/1.1',
        ]);
        $bodyPayload = rtrim(chunk_split(base64_encode($htmlBody), 76, "\r\n"));
    }

    $resData = $cmd($headers . "\r\n\r\n" . $bodyPayload . "\r\n.");
    $cmd('QUIT');
    fclose($sock);

    if (substr($resData, 0, 3) === '250') {
        return ['success' => true, 'channel' => 'smtp', 'message' => 'Email terkirim via SMTP cPanel (' . $port . ').'];
    }
    return ['success' => false, 'channel' => 'failed', 'message' => 'SMTP DATA gagal: ' . $resData];
}

/**
 * Dispatcher Utama Berlapis: Google Apps Script Relay -> SMTP SSL 465 -> SMTP TLS 587
 * Catatan: Tidak lagi melampirkan file logo. Lampiran hanya dokumen resmi (Kuitansi PDF & Mutasi PDF).
 */
function siakad_send_email(string $to, string $subject, string $htmlBody, string $fromName = '', array $attachments = []): array {
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'channel' => 'failed', 'message' => 'Format alamat Gmail tidak valid: ' . $to];
    }
    if ($fromName === '') {
        $fromName = defined('ILMUNA_SMTP_FROM_NAME') ? ILMUNA_SMTP_FROM_NAME : 'Ilmuna SIAKAD';
    }

    // Layer 1: Google Apps Script Relay (Port 443)
    $relayRes = siakad_mail_send_via_relay($to, $subject, $htmlBody, $fromName, $attachments);
    if (!empty($relayRes['success'])) {
        return $relayRes;
    }

    // Layer 2: SMTP SSL 465
    $smtp1 = siakad_mail_send_via_smtp($to, $subject, $htmlBody, $fromName, 465, 'ssl', $attachments);
    if (!empty($smtp1['success'])) {
        return $smtp1;
    }

    // Layer 3: SMTP TLS 587
    $smtp2 = siakad_mail_send_via_smtp($to, $subject, $htmlBody, $fromName, 587, 'tls', $attachments);
    if (!empty($smtp2['success'])) {
        return $smtp2;
    }

    return [
        'success' => false,
        'channel' => 'failed',
        'message' => 'Relay: ' . $relayRes['message'] . ' | SMTP465: ' . $smtp1['message'] . ' | SMTP587: ' . $smtp2['message'],
    ];
}

/**
 * Kerangka Template HTML Lumina Gold Resmi Ilmuna SIAKAD
 */
function siakad_mail_wrap_html(string $badgeTitle, string $headline, string $innerHtml, array $sekolah): string {
    $namaSekolah = siakad_e($sekolah['nama_sekolah'] ?? 'Ilmuna Academy');
    $portalUrl   = BASE_URL . '/dashboard/orang-tua';
    $tahun       = date('Y');
    return <<<HTML
<!DOCTYPE html>
<html lang="id">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"></head>
<body style="margin:0;padding:0;background:#F8FAFC;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1D3B5E;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#F8FAFC;padding:24px 10px;">
<tr><td align="center">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:590px;background:#FFFFFF;border-radius:18px;overflow:hidden;border:1px solid #E2E8F0;box-shadow:0 10px 28px rgba(29,59,94,0.08);">
  <tr>
    <td style="background:linear-gradient(135deg,#1D3B5E 0%,#0D7A87 100%);padding:28px 26px;text-align:center;border-bottom:4px solid #52B2DC;">
      <div style="display:inline-block;padding:4px 14px;border-radius:99px;background:rgba(82, 178, 220,0.22);border:1px solid rgba(82, 178, 220,0.55);color:#BAE6FD;font-size:11px;font-weight:800;letter-spacing:0.8px;text-transform:uppercase;margin-bottom:10px;">{$badgeTitle}</div>
      <h1 style="margin:0 0 6px;color:#FFFFFF;font-size:21px;font-weight:800;line-height:1.3;">{$headline}</h1>
      <p style="margin:0;color:#BAE6FD;font-size:12.5px;font-weight:700;">{$namaSekolah} · Ilmuna SIAKAD</p>
    </td>
  </tr>
  <tr>
    <td style="padding:26px 26px 18px;font-size:13.5px;line-height:1.65;color:#334155;">
      {$innerHtml}
      <div style="text-align:center;margin:22px 0 8px;">
        <a href="{$portalUrl}" target="_blank" style="display:inline-block;padding:12px 28px;border-radius:10px;background:linear-gradient(135deg,#0D7A87 0%,#1D3B5E 100%);color:#FFFFFF;font-weight:800;font-size:14px;text-decoration:none;">Buka Portal Orang Tua SIAKAD</a>
      </div>
    </td>
  </tr>
  <tr>
    <td style="padding:18px 24px;background:#F8FAFC;border-top:1px solid #E2E8F0;text-align:center;font-size:11.5px;color:#64748B;">
      <strong>{$namaSekolah}</strong> — Sistem Informasi Akademik &amp; Pembayaran GSM<br>
      Email otomatis Ilmuna SIAKAD &copy; {$tahun}. Mohon tidak membalas email ini.
    </td>
  </tr>
</table>
</td></tr></table>
</body></html>
HTML;
}

/**
 * Catat hasil pengiriman email ke gsm_notif_logs
 */
function siakad_log_gsm_notif(PDO $pdo, array $entry): void {
    try {
        $st = $pdo->prepare("
            INSERT INTO gsm_notif_logs
            (id_tagihan, id_pembayaran, email_tujuan, notif_type, subject, send_channel, status, error_message, sent_date)
            VALUES (:tid, :pid, :em, :typ, :sub, :ch, :stt, :err, CURDATE())
        ");
        $st->execute([
            'tid' => !empty($entry['id_tagihan']) ? (int)$entry['id_tagihan'] : null,
            'pid' => !empty($entry['id_pembayaran']) ? (int)$entry['id_pembayaran'] : null,
            'em'  => (string)$entry['email_tujuan'],
            'typ' => (string)$entry['notif_type'],
            'sub' => substr((string)$entry['subject'], 0, 200),
            'ch'  => in_array($entry['send_channel'] ?? '', ['google_relay', 'smtp', 'failed'], true) ? $entry['send_channel'] : 'failed',
            'stt' => ($entry['status'] ?? '') === 'sent' ? 'sent' : 'failed',
            'err' => !empty($entry['error_message']) ? (string)$entry['error_message'] : null,
        ]);
    } catch (Throwable $e) {
        error_log('[SIAKAD gsm_notif_logs] ' . $e->getMessage());
    }
}

/**
 * 1 & 2. Kirim Pengingat Pembayaran GSM (H-3, Jatuh Tempo, Tunggakan) — mendukung Multi-Anak dalam 1 Email!
 */
function siakad_send_gsm_reminder_email(PDO $pdo, string $emailTujuan, string $namaOrtu, array $tagihanItems, string $notifType = 'reminder_h3'): array {
    $sekolah  = siakad_get_sekolah($pdo);
    $bankInfo = siakad_get_setting($pdo, 'gsm_bank_info', 'BSI / Pembayaran Online Web SIAKAD');

    $labelMap = [
        'reminder_h3'      => ['PENGINGAT H-3 JATUH TEMPO GSM', 'Waktunya Pembayaran Iuran GSM Bulanan'],
        'reminder_due'     => ['JATUH TEMPO HARI INI — GSM', 'Pengingat Jatuh Tempo Pembayaran GSM'],
        'reminder_overdue' => ['TUNGGAKAN PEMBAYARAN GSM', 'Pemberitahuan Tagihan GSM Melewati Jatuh Tempo'],
    ];
    [$badge, $headline] = $labelMap[$notifType] ?? $labelMap['reminder_h3'];

    $totalAll = 0;
    $rowsHtml = '';
    foreach ($tagihanItems as $t) {
        $nom = (float)$t['nominal_tagihan'];
        $totalAll += $nom;
        $bulanNama = siakad_bulan_indo((int)$t['bulan_angka']) . ' ' . (int)$t['tahun_tagihan'];
        $rowsHtml .= '<tr>'
            . '<td style="padding:9px 10px;border-bottom:1px solid #E2E8F0;font-weight:700;color:#1D3B5E;">' . siakad_e($t['nama_lengkap']) . '<br><span style="font-size:11px;font-weight:500;color:#64748B;">' . siakad_e($t['nama_kelas'] ?? '-') . '</span></td>'
            . '<td style="padding:9px 10px;border-bottom:1px solid #E2E8F0;">' . siakad_e($bulanNama) . '</td>'
            . '<td style="padding:9px 10px;border-bottom:1px solid #E2E8F0;white-space:nowrap;">' . siakad_tanggal_indo($t['jatuh_tempo']) . '</td>'
            . '<td style="padding:9px 10px;border-bottom:1px solid #E2E8F0;text-align:right;font-weight:800;color:#0D7A87;">' . siakad_format_rupiah($nom) . '</td>'
            . '</tr>';
    }

    $inner = '<p style="margin:0 0 12px;"><strong>Assalamu\'alaikum Warahmatullahi Wabarakatuh,</strong><br>Yth. Bapak/Ibu <strong style="color:#0D7A87;">' . siakad_e($namaOrtu ?: 'Orang Tua / Wali') . '</strong>,</p>'
        . '<p style="margin:0 0 16px;">Kami menginformasikan rincian tagihan iuran <strong>Gerakan Sekolah Mengaji (GSM)</strong> untuk ananda berikut ini:</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border:1px solid #E2E8F0;border-radius:12px;overflow:hidden;margin-bottom:16px;font-size:12.5px;">'
        . '<thead><tr style="background:#1D3B5E;color:#FFFFFF;"><th style="padding:9px 10px;text-align:left;">Nama Siswa</th><th style="padding:9px 10px;text-align:left;">Bulan</th><th style="padding:9px 10px;text-align:left;">Jatuh Tempo</th><th style="padding:9px 10px;text-align:right;">Nominal</th></tr></thead>'
        . '<tbody>' . $rowsHtml . '</tbody>'
        . '<tfoot><tr style="background:#E0F2FE;"><td colspan="3" style="padding:10px;font-weight:800;color:#1D3B5E;">TOTAL TAGIHAN</td><td style="padding:10px;text-align:right;font-weight:900;color:#1D3B5E;font-size:14px;">' . siakad_format_rupiah($totalAll) . '</td></tr></tfoot>'
        . '</table>'
        . '<div style="background:#F0F9FF;border-left:4px solid #0D7A87;border-radius:8px;padding:12px 14px;font-size:12.5px;">'
        . '<strong>Cara Pembayaran Mudah:</strong><br>'
        . '1. <strong>Bayar Online via Web SIAKAD</strong> (QRIS / Virtual Account / E-Wallet — otomatis lunas instan).<br>'
        . '2. <strong>Tunai / Cash di Sekolah</strong> melalui Bendahara GSM.<br>'
        . 'Info Rekening Sekolah: <strong>' . siakad_e($bankInfo) . '</strong>'
        . '</div>';

    $subject = '[' . ($sekolah['nama_sekolah'] ?? 'Ilmuna SIAKAD') . '] ' . $headline . ' (' . siakad_format_rupiah($totalAll) . ')';
    $html    = siakad_mail_wrap_html($badge, $headline, $inner, $sekolah);
    $res     = siakad_send_email($emailTujuan, $subject, $html);

    foreach ($tagihanItems as $t) {
        siakad_log_gsm_notif($pdo, [
            'id_tagihan'    => (int)$t['id'],
            'email_tujuan'  => $emailTujuan,
            'notif_type'    => $notifType,
            'subject'       => $subject,
            'send_channel'  => $res['channel'],
            'status'        => !empty($res['success']) ? 'sent' : 'failed',
            'error_message' => !empty($res['success']) ? null : $res['message'],
        ]);
    }
    return $res;
}

/**
 * 3. Kirim Bukti Mutasi & Pelunasan GSM Real-Time ke Gmail Orang Tua
 */
function siakad_send_gsm_paid_email(PDO $pdo, array $ctx): array {
    $email = trim((string)($ctx['email_tujuan'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'channel' => 'failed', 'message' => 'Email orang tua belum terdaftar.'];
    }
    if (siakad_get_setting($pdo, 'gsm_notif_paid_enabled', '1') !== '1') {
        return ['success' => false, 'channel' => 'failed', 'message' => 'Notifikasi email lunas dinonaktifkan di pengaturan.'];
    }

    $sekolah  = siakad_get_sekolah($pdo);
    $kodeMut  = siakad_e($ctx['kode_mutasi'] ?? '-');
    $namaAnak = siakad_e($ctx['nama_siswa'] ?? '-');
    $kelas    = siakad_e($ctx['nama_kelas'] ?? '-');
    $bulan    = siakad_e($ctx['bulan_label'] ?? '-');
    $nominal  = siakad_format_rupiah($ctx['nominal_bayar'] ?? 0);
    $metode   = siakad_e($ctx['metode_bayar'] ?? 'Tunai');
    $tglVerif = siakad_tanggal_indo($ctx['verified_at'] ?? date('Y-m-d H:i:s'), true);
    $petugas  = siakad_e($ctx['verified_by'] ?? 'Sistem Otomatis');
    $sisaBln  = (int)($ctx['sisa_belum_lunas'] ?? 0);
    $namaOrtu = siakad_e($ctx['nama_ortu'] ?? 'Orang Tua / Wali');

    $inner = '<p style="margin:0 0 12px;"><strong>Assalamu\'alaikum Warahmatullahi Wabarakatuh,</strong><br>Yth. Bapak/Ibu <strong style="color:#0D7A87;">' . $namaOrtu . '</strong>,</p>'
        . '<p style="margin:0 0 16px;">Alhamdulillah, pembayaran iuran <strong>Gerakan Sekolah Mengaji (GSM)</strong> telah <strong>LUNAS &amp; TERCATAT</strong> pada Buku Mutasi Kas sekolah. Berikut bukti mutasi resmi Anda:</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#F8FAFC;border:1.5px solid #CBD5E1;border-top:4px solid #10B981;border-radius:12px;margin-bottom:16px;font-size:13px;">'
        . '<tr><td style="padding:10px 14px;color:#64748B;width:42%;">No. Referensi Mutasi</td><td style="padding:10px 14px;font-weight:800;font-family:monospace;color:#1D3B5E;">' . $kodeMut . '</td></tr>'
        . '<tr><td style="padding:10px 14px;color:#64748B;border-top:1px dashed #E2E8F0;">Nama Siswa / Kelas</td><td style="padding:10px 14px;font-weight:700;border-top:1px dashed #E2E8F0;">' . $namaAnak . ' (' . $kelas . ')</td></tr>'
        . '<tr><td style="padding:10px 14px;color:#64748B;border-top:1px dashed #E2E8F0;">Tagihan Bulan</td><td style="padding:10px 14px;font-weight:700;border-top:1px dashed #E2E8F0;">' . $bulan . '</td></tr>'
        . '<tr><td style="padding:10px 14px;color:#64748B;border-top:1px dashed #E2E8F0;">Nominal Dibayar</td><td style="padding:10px 14px;font-weight:900;font-size:15px;color:#059669;border-top:1px dashed #E2E8F0;">' . $nominal . ' (LUNAS)</td></tr>'
        . '<tr><td style="padding:10px 14px;color:#64748B;border-top:1px dashed #E2E8F0;">Metode &amp; Verifikasi</td><td style="padding:10px 14px;border-top:1px dashed #E2E8F0;">' . $metode . ' · ' . $petugas . '</td></tr>'
        . '<tr><td style="padding:10px 14px;color:#64748B;border-top:1px dashed #E2E8F0;">Waktu Tercatat</td><td style="padding:10px 14px;border-top:1px dashed #E2E8F0;">' . $tglVerif . '</td></tr>'
        . '</table>'
        . '<p style="margin:0 0 12px;font-size:12.5px;color:#475569;">Status tagihan s.d. bulan ini (' . siakad_e(siakad_bulan_indo((int)date('n')) . ' ' . date('Y')) . '): <strong>' . ($sisaBln > 0 ? ($sisaBln . ' bulan belum lunas') : 'Semua tagihan s.d. bulan ini sudah LUNAS') . '</strong>.</p>'
        . '<div style="background:#ECFDF5;border-left:4px solid #10B981;border-radius:8px;padding:10px 14px;font-size:12px;color:#065F46;">'
        . '<strong>Lampiran PDF Resmi Terlampir di Gmail Ini:</strong><br>'
        . '1. <strong>Kuitansi Pembayaran GSM (.pdf)</strong> — dilengkapi QR Code verifikasi keaslian.<br>'
        . '2. <strong>Bukti Mutasi &amp; Riwayat Pembayaran GSM (.pdf)</strong> — rekap mutasi kas &amp; status pembayaran s.d. bulan ini.'
        . '</div>';

    // Bangun 2 lampiran PDF resmi: Kuitansi GSM (.pdf) & Bukti Mutasi GSM (.pdf)
    $attachments = [];
    try {
        $kuitansiPdf = siakad_build_gsm_kuitansi_pdf_bytes($pdo, $ctx);
        if (!empty($kuitansiPdf['bytes'])) {
            $attachments[] = [
                'filename'      => $kuitansiPdf['filename'],
                'mimeType'      => 'application/pdf',
                'bytes'         => $kuitansiPdf['bytes'],
                'contentBase64' => base64_encode($kuitansiPdf['bytes']),
            ];
        }
        $mutasiPdf = siakad_build_gsm_mutasi_pdf_bytes($pdo, $ctx);
        if (!empty($mutasiPdf['bytes'])) {
            $attachments[] = [
                'filename'      => $mutasiPdf['filename'],
                'mimeType'      => 'application/pdf',
                'bytes'         => $mutasiPdf['bytes'],
                'contentBase64' => base64_encode($mutasiPdf['bytes']),
            ];
        }
    } catch (Throwable $e) {
        error_log('[SIAKAD PDF Attachment] ' . $e->getMessage());
    }

    $subject = '[LUNAS GSM] Kuitansi & Bukti Mutasi ' . ($ctx['kode_mutasi'] ?? '') . ' — ' . ($ctx['nama_siswa'] ?? '') . ' (' . ($ctx['bulan_label'] ?? '') . ')';
    $html    = siakad_mail_wrap_html('KUITANSI & BUKTI MUTASI GSM', 'Pembayaran GSM Berhasil & Lunas', $inner, $sekolah);
    $res     = siakad_send_email($email, $subject, $html, '', $attachments);

    siakad_log_gsm_notif($pdo, [
        'id_tagihan'    => $ctx['id_tagihan'] ?? null,
        'id_pembayaran' => $ctx['id_pembayaran'] ?? null,
        'email_tujuan'  => $email,
        'notif_type'    => 'payment_verified',
        'subject'       => $subject,
        'send_channel'  => $res['channel'],
        'status'        => !empty($res['success']) ? 'sent' : 'failed',
        'error_message' => !empty($res['success']) ? null : $res['message'],
    ]);
    return $res;
}

/**
 * 4. Kirim Pemberitahuan Bukti Transfer Perlu Diperbaiki
 */
function siakad_send_gsm_rejected_email(PDO $pdo, array $ctx): array {
    $email = trim((string)($ctx['email_tujuan'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'channel' => 'failed', 'message' => 'Email orang tua belum terdaftar.'];
    }
    $sekolah = siakad_get_sekolah($pdo);
    $inner = '<p>Yth. Bapak/Ibu <strong>' . siakad_e($ctx['nama_ortu'] ?? 'Orang Tua / Wali') . '</strong>,</p>'
        . '<p>Mohon maaf, verifikasi pembayaran GSM untuk ananda <strong>' . siakad_e($ctx['nama_siswa'] ?? '-') . '</strong> bulan <strong>' . siakad_e($ctx['bulan_label'] ?? '-') . '</strong> belum dapat disetujui dengan alasan:</p>'
        . '<div style="background:#FEF2F2;border-left:4px solid #DC2626;padding:12px 14px;border-radius:8px;color:#991B1B;font-weight:700;margin:12px 0;">' . siakad_e($ctx['alasan'] ?? 'Bukti tidak terbaca / nominal belum sesuai.') . '</div>'
        . '<p>Silakan masuk ke Portal Orang Tua SIAKAD untuk melakukan pembayaran ulang melalui Payment Gateway atau mengunggah bukti transfer yang jelas.</p>';

    $subject = '[PERLU PERBAIKAN] Pembayaran GSM ' . ($ctx['nama_siswa'] ?? '') . ' (' . ($ctx['bulan_label'] ?? '') . ')';
    $html    = siakad_mail_wrap_html('KONFIRMASI BUKTI PEMBAYARAN', 'Bukti Pembayaran GSM Perlu Diperbaiki', $inner, $sekolah);
    $res     = siakad_send_email($email, $subject, $html);

    siakad_log_gsm_notif($pdo, [
        'id_tagihan'    => $ctx['id_tagihan'] ?? null,
        'id_pembayaran' => $ctx['id_pembayaran'] ?? null,
        'email_tujuan'  => $email,
        'notif_type'    => 'payment_rejected',
        'subject'       => $subject,
        'send_channel'  => $res['channel'],
        'status'        => !empty($res['success']) ? 'sent' : 'failed',
        'error_message' => !empty($res['success']) ? null : $res['message'],
    ]);
    return $res;
}
