<?php
/**
 * ElevenLabs Conversational AI Voice Agent Webhook & Custom Tools Endpoint
 * -------------------------------------------------------------------------
 * Supports:
 *   1. Mid-Call Custom Tools (Authenticated via X-Voice-Token or Bearer token):
 *        POST ?tool=lead_context       - Fetch lead details & recent responses
 *        POST ?tool=lookup_product     - Live SKU / product Rent/Buy/Stock lookup
 *        POST ?tool=check_slots        - Available Vile Parle trial slots (blocks Mondays)
 *        POST ?tool=book_trial         - Book showroom trial / video call + update lead
 *        POST ?tool=send_whatsapp_link - Prepare & log WhatsApp follow-up snippet
 *
 *   2. Post-Call Webhooks (Authenticated via ElevenLabs-Signature HMAC-SHA256
 *      using `elevenlabs_webhook_secret`, or X-Voice-Token):
 *        post_call_transcription       - Saves transcript, AI summary & updates lead
 *        post_call_audio               - Decodes & stores MP3 in protected storage
 *        call_initiation_failure       - Logs unanswered / failed call reason
 *
 *   3. Health Check:
 *        GET                           - Returns endpoint status (no secrets leaked)
 */

@ini_set('display_errors', '0');
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../autoload.php';
require_once __DIR__ . '/../config.php';
@restore_error_handler();
@restore_exception_handler();

use API\Core\Database;
use API\Models\ProductModel;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function voiceJson(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function voiceNormalizePhone(?string $raw): string
{
    $s = trim((string)$raw);
    if ($s === '' || stripos($s, 'user_') === 0 || preg_match('/[a-zA-Z]{2,}/', $s)) {
        return '';
    }
    $d = preg_replace('/\D+/', '', $s);
    if (strlen($d) > 10 && substr($d, 0, 2) === '91') {
        $d = substr($d, 2);
    }
    if (strlen($d) < 9 || strlen($d) > 12) {
        return '';
    }
    if (strlen($d) > 10) {
        $d = substr($d, -10);
    }
    return $d;
}

function voiceEnsureStorageDir(): string
{
    $dir = dirname(__DIR__) . '/storage/call_recordings';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $htaccess = $dir . '/.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
    $indexGuard = $dir . '/index.php';
    if (!is_file($indexGuard)) {
        @file_put_contents($indexGuard, "<?php http_response_code(403); exit('Forbidden');\n");
    }
    return $dir;
}

function voiceEnsureSchema($db): void
{
    if (!$db) return;
    @mysqli_set_charset($db, 'utf8mb4');

    @mysqli_query($db, "CREATE TABLE IF NOT EXISTS site_settings (
        setting_key VARCHAR(100) PRIMARY KEY,
        setting_value TEXT,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($db, "CREATE TABLE IF NOT EXISTS leads (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(150) NOT NULL,
        phone VARCHAR(40) NOT NULL DEFAULT '',
        wa_number VARCHAR(40) NOT NULL DEFAULT '',
        email VARCHAR(150) NOT NULL DEFAULT '',
        location VARCHAR(120) NOT NULL DEFAULT '',
        source VARCHAR(50) NOT NULL DEFAULT 'contact_form',
        subject VARCHAR(180) NOT NULL DEFAULT '',
        message TEXT NULL,
        product_id INT NOT NULL DEFAULT 0,
        product_sku VARCHAR(64) NOT NULL DEFAULT '',
        product_name VARCHAR(255) NOT NULL DEFAULT '',
        event_date VARCHAR(48) NOT NULL DEFAULT '',
        budget VARCHAR(64) NOT NULL DEFAULT '',
        status VARCHAR(32) NOT NULL DEFAULT 'new',
        priority VARCHAR(16) NOT NULL DEFAULT 'normal',
        notes TEXT NULL,
        assigned_to VARCHAR(80) NOT NULL DEFAULT '',
        ai_score INT NOT NULL DEFAULT 0,
        ai_summary VARCHAR(255) NOT NULL DEFAULT '',
        last_response TEXT NULL,
        next_followup_at VARCHAR(48) NOT NULL DEFAULT '',
        response_count INT NOT NULL DEFAULT 0,
        ip_address VARCHAR(64) NOT NULL DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_status (status),
        INDEX idx_source (source),
        INDEX idx_phone (phone(20)),
        INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($db, "CREATE TABLE IF NOT EXISTS lead_responses (
        id INT AUTO_INCREMENT PRIMARY KEY,
        lead_id INT NOT NULL,
        channel VARCHAR(32) NOT NULL DEFAULT 'whatsapp',
        direction VARCHAR(20) NOT NULL DEFAULT 'inbound',
        message TEXT NOT NULL,
        recorded_by VARCHAR(80) NOT NULL DEFAULT 'Admin',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_lead (lead_id),
        INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($db, "CREATE TABLE IF NOT EXISTS lead_calls (
        id INT AUTO_INCREMENT PRIMARY KEY,
        lead_id INT NOT NULL DEFAULT 0,
        provider VARCHAR(24) NOT NULL DEFAULT 'elevenlabs',
        conversation_id VARCHAR(120) NOT NULL,
        agent_id VARCHAR(120) NOT NULL DEFAULT '',
        caller_phone VARCHAR(40) NOT NULL DEFAULT '',
        direction VARCHAR(20) NOT NULL DEFAULT 'outbound',
        status VARCHAR(32) NOT NULL DEFAULT 'completed',
        duration_secs INT NOT NULL DEFAULT 0,
        summary TEXT NULL,
        transcript_text MEDIUMTEXT NULL,
        transcript_json MEDIUMTEXT NULL,
        evaluation_json TEXT NULL,
        audio_file VARCHAR(255) NOT NULL DEFAULT '',
        audio_bytes INT NOT NULL DEFAULT 0,
        booked_slot VARCHAR(100) NOT NULL DEFAULT '',
        failure_reason VARCHAR(255) NOT NULL DEFAULT '',
        raw_payload MEDIUMTEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_conv_id (conversation_id),
        INDEX idx_lead_calls (lead_id),
        INDEX idx_call_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $lcCols = [];
    if ($cr = @mysqli_query($db, "SHOW COLUMNS FROM lead_calls")) {
        while ($cRow = mysqli_fetch_assoc($cr)) $lcCols[$cRow['Field']] = true;
    }
    if (!isset($lcCols['provider'])) {
        @mysqli_query($db, "ALTER TABLE lead_calls ADD COLUMN provider VARCHAR(24) NOT NULL DEFAULT 'elevenlabs' AFTER lead_id");
    }

    @mysqli_query($db, "CREATE TABLE IF NOT EXISTS lead_appointments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        lead_id INT NOT NULL DEFAULT 0,
        customer_name VARCHAR(150) NOT NULL,
        customer_phone VARCHAR(40) NOT NULL DEFAULT '',
        appointment_type VARCHAR(32) NOT NULL DEFAULT 'studio_trial',
        appointment_date DATE NOT NULL,
        slot_time VARCHAR(24) NOT NULL,
        product_sku VARCHAR(120) NOT NULL DEFAULT '',
        notes TEXT NULL,
        status VARCHAR(24) NOT NULL DEFAULT 'scheduled',
        source VARCHAR(32) NOT NULL DEFAULT 'ai_voice',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_appt_date (appointment_date, slot_time),
        INDEX idx_appt_lead (lead_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @mysqli_query($db, "CREATE TABLE IF NOT EXISTS lead_todos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        lead_id INT NOT NULL DEFAULT 0,
        call_id INT NOT NULL DEFAULT 0,
        title VARCHAR(255) NOT NULL,
        action_type VARCHAR(32) NOT NULL DEFAULT 'whatsapp',
        priority VARCHAR(16) NOT NULL DEFAULT 'normal',
        due_date VARCHAR(32) NOT NULL DEFAULT '',
        suggested_sku_query VARCHAR(120) NOT NULL DEFAULT '',
        whatsapp_draft TEXT NULL,
        status VARCHAR(24) NOT NULL DEFAULT 'open',
        created_by VARCHAR(60) NOT NULL DEFAULT 'Gemini AI',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_todo_lead (lead_id),
        INDEX idx_todo_status (status),
        INDEX idx_todo_call (call_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function voiceGetGeminiKey($db): string
{
    if ($db) {
        $r = @mysqli_query($db, "SELECT setting_value FROM site_settings WHERE setting_key = 'gemini_api_key' LIMIT 1");
        if ($r && ($row = mysqli_fetch_assoc($r)) && trim((string)$row['setting_value']) !== '') {
            return trim((string)$row['setting_value']);
        }
    }
    $envKey = trim((string)(getenv('GEMINI_API_KEY') ?: ''));
    if ($envKey !== '') return $envKey;
    $secretsPath = dirname(__DIR__, 2) . '/new_admin/Config/secrets.php';
    if (is_file($secretsPath)) {
        $sec = @include $secretsPath;
        if (is_array($sec) && !empty($sec['GEMINI_API_KEY'])) {
            return trim((string)$sec['GEMINI_API_KEY']);
        }
    }
    return '';
}

function voiceAutoAnalyzeAndCreateTodos($db, int $callId, int $leadId, string $transcriptText, string $summary): void
{
    $apiKey = voiceGetGeminiKey($db);
    if ($apiKey === '' || $callId <= 0 || ($transcriptText === '' && $summary === '')) return;

    $lead = $leadId > 0 ? mysqli_fetch_assoc(@mysqli_query($db, "SELECT id, name, phone, location, event_date, budget, product_sku, subject, status FROM leads WHERE id = $leadId LIMIT 1")) : null;
    $today = date('Y-m-d');
    $srcText = mb_substr($transcriptText !== '' ? $transcriptText : $summary, 0, 9000);
    $prompt = "You are Sales Ops AI for Sri Shringarr Fashion Studio (Vile Parle East, Mumbai; Bridal Lehengas & Jewellery Rent/Buy; closed Mondays; pan-India courier 2-3 days).\n"
        . "Today: {$today}. Lead: " . json_encode($lead ?: [], JSON_UNESCAPED_UNICODE) . "\n"
        . "Call Transcript:\n{$srcText}\n\n"
        . "Return ONLY JSON: {\"summary\":\"...\",\"lead_score\":80,\"recommended_status\":\"follow_up\",\"priority\":\"high\",\"extracted_updates\":{\"customer_name\":\"\",\"location\":\"\",\"budget\":\"\",\"event_date\":\"\",\"product_sku\":\"\",\"occasion\":\"\"},\"whatsapp_followup\":\"...\",\"todos\":[{\"title\":\"...\",\"action_type\":\"whatsapp|call|video_call|studio_trial|quote|other\",\"priority\":\"high|normal\",\"due_date\":\"{$today}\",\"suggested_sku_query\":\"\"}],\"appointment\":{\"should_book\":false,\"appointment_type\":\"studio_trial|video_call\",\"date\":\"\",\"slot_time\":\"\",\"notes\":\"\"}}. Create 1-4 concrete todos (e.g. send matching red lehenga on WhatsApp). Never book Monday.";

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash:generateContent?key=' . rawurlencode($apiKey);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode([
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => ['temperature' => 0.2, 'responseMimeType' => 'application/json'],
        ], JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    if ($code !== 200 || !is_string($raw)) return;
    $outer = json_decode($raw, true);
    $jsonTxt = (string)($outer['candidates'][0]['content']['parts'][0]['text'] ?? '');
    $ai = json_decode($jsonTxt, true);
    if (!is_array($ai)) return;

    $ext = is_array($ai['extracted_updates'] ?? null) ? $ai['extracted_updates'] : [];
    if ($leadId === 0 && !empty($ext['customer_name'])) {
        $nEsc = mysqli_real_escape_string($db, trim((string)$ext['customer_name']));
        if (strlen($nEsc) >= 3 && ($mr = @mysqli_query($db, "SELECT id FROM leads WHERE LOWER(name) = LOWER('$nEsc') ORDER BY id DESC LIMIT 1")) && ($mrow = mysqli_fetch_assoc($mr))) {
            $leadId = (int)$mrow['id'];
            @mysqli_query($db, "UPDATE lead_calls SET lead_id = $leadId WHERE id = $callId LIMIT 1");
        }
    }

    $aiSum = trim((string)($ai['summary'] ?? $summary));
    $evalJson = json_encode($ai, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stmtC = @mysqli_prepare($db, "UPDATE lead_calls SET summary = ?, evaluation_json = ? WHERE id = ? LIMIT 1");
    if ($stmtC) {
        mysqli_stmt_bind_param($stmtC, 'ssi', $aiSum, $evalJson, $callId);
        @mysqli_stmt_execute($stmtC);
        mysqli_stmt_close($stmtC);
    }

    if ($leadId > 0) {
        $score = max(1, min(100, (int)($ai['lead_score'] ?? 60)));
        $pri = in_array($ai['priority'] ?? '', ['high', 'normal', 'low'], true) ? $ai['priority'] : 'normal';
        $st = in_array($ai['recommended_status'] ?? '', ['new', 'contacted', 'trial_scheduled', 'follow_up', 'converted', 'lost'], true) ? $ai['recommended_status'] : 'follow_up';
        $sets = ['ai_score = ?', 'ai_summary = ?', 'priority = ?'];
        $types = 'iss';
        $params = [$score, mb_substr($aiSum, 0, 250), $pri];
        if (!in_array((string)($lead['status'] ?? ''), ['converted', 'lost'], true)) {
            $sets[] = 'status = ?'; $types .= 's'; $params[] = $st;
        }
        foreach (['location' => 120, 'budget' => 64, 'event_date' => 48, 'product_sku' => 64, 'occasion' => 180] as $fk => $ml) {
            if (!empty($ext[$fk])) {
                $col = $fk === 'occasion' ? 'subject' : $fk;
                $sets[] = "$col = ?"; $types .= 's'; $params[] = mb_substr(trim((string)$ext[$fk]), 0, $ml);
            }
        }
        $types .= 'i'; $params[] = $leadId;
        if ($stmtL = @mysqli_prepare($db, 'UPDATE leads SET ' . implode(', ', $sets) . ' WHERE id = ? LIMIT 1')) {
            mysqli_stmt_bind_param($stmtL, $types, ...$params);
            @mysqli_stmt_execute($stmtL);
            mysqli_stmt_close($stmtL);
        }
    }

    $waDraft = trim((string)($ai['whatsapp_followup'] ?? ''));
    foreach (($ai['todos'] ?? []) as $t) {
        if (!is_array($t)) continue;
        $title = mb_substr(trim((string)($t['title'] ?? '')), 0, 255);
        if ($title === '') continue;
        $actType = in_array($t['action_type'] ?? '', ['whatsapp', 'call', 'video_call', 'studio_trial', 'quote', 'other'], true) ? $t['action_type'] : 'whatsapp';
        $tPri = in_array($t['priority'] ?? '', ['high', 'normal', 'low'], true) ? $t['priority'] : 'normal';
        $due = mb_substr(trim((string)($t['due_date'] ?? $today)), 0, 32);
        $skuQ = mb_substr(trim((string)($t['suggested_sku_query'] ?? '')), 0, 120);
        $tWa = $actType === 'whatsapp' ? $waDraft : '';
        $tEsc = mysqli_real_escape_string($db, $title);
        if (mysqli_fetch_row(@mysqli_query($db, "SELECT id FROM lead_todos WHERE call_id = $callId AND title = '$tEsc' LIMIT 1"))) continue;
        if ($stmtT = @mysqli_prepare($db, "INSERT INTO lead_todos (lead_id, call_id, title, action_type, priority, due_date, suggested_sku_query, whatsapp_draft, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'open', 'Gemini AI')")) {
            mysqli_stmt_bind_param($stmtT, 'iissssss', $leadId, $callId, $title, $actType, $tPri, $due, $skuQ, $tWa);
            @mysqli_stmt_execute($stmtT);
            mysqli_stmt_close($stmtT);
        }
    }
}

function voiceGetSettings($db): array
{
    $keys = [
        'elevenlabs_webhook_secret',
        'voice_tool_token',
        'elevenlabs_api_key',
        'elevenlabs_agent_id',
        'whatsapp_number',
        'store_hours',
        'store_address',
        'store_phone',
    ];
    $out = [
        'elevenlabs_webhook_secret' => trim((string)(getenv('ELEVENLABS_WEBHOOK_SECRET') ?: '')),
        'voice_tool_token'          => trim((string)(getenv('VOICE_TOOL_TOKEN') ?: '')),
        'elevenlabs_api_key'        => trim((string)(getenv('ELEVENLABS_API_KEY') ?: '')),
        'elevenlabs_agent_id'       => trim((string)(getenv('ELEVENLABS_AGENT_ID') ?: '')),
        'whatsapp_number'           => '917400413163',
        'store_hours'               => 'Tue-Sun 11:00 AM - 8:00 PM (Closed Monday)',
        'store_address'             => 'Shyamkamal Building B/1, Office No. 104, 1st Floor, Agarwal Market, Vile Parle East, Mumbai - 400057',
        'store_phone'               => '+91-7400413163',
    ];
    if (!$db) return $out;
    $in = "'" . implode("','", array_map(fn($k) => mysqli_real_escape_string($db, $k), $keys)) . "'";
    if ($res = @mysqli_query($db, "SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN ($in)")) {
        while ($row = mysqli_fetch_assoc($res)) {
            $k = (string)$row['setting_key'];
            $v = trim((string)$row['setting_value']);
            if ($v !== '' && array_key_exists($k, $out)) {
                $out[$k] = $v;
            }
        }
    }
    return $out;
}

function voiceGetHeader(string $name): string
{
    $target = strtolower($name);
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower((string)$k) === $target) {
                return trim((string)$v);
            }
        }
    }
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return trim((string)($_SERVER[$serverKey] ?? ''));
}

function voiceVerifyToolToken(array $settings): bool
{
    $expected = $settings['voice_tool_token'] ?? '';
    if ($expected === '') {
        return false;
    }
    $provided = voiceGetHeader('X-Voice-Token');
    if ($provided === '') {
        $auth = voiceGetHeader('Authorization');
        if (stripos($auth, 'Bearer ') === 0) {
            $provided = trim(substr($auth, 7));
        }
    }
    return $provided !== '' && hash_equals($expected, $provided);
}

/**
 * Verifies ElevenLabs-Signature header format: "t=<unix>,v0=<hex_hmac_sha256>"
 */
function voiceVerifyElevenLabsSignature(string $rawBody, string $secret): bool
{
    if ($secret === '') return false;
    $header = voiceGetHeader('ElevenLabs-Signature');
    if ($header === '') return false;

    $timestamp = '';
    $signatures = [];
    foreach (explode(',', $header) as $part) {
        $kv = explode('=', trim($part), 2);
        if (count($kv) !== 2) continue;
        if ($kv[0] === 't') {
            $timestamp = $kv[1];
        } elseif ($kv[0] === 'v0') {
            $signatures[] = $kv[1];
        }
    }
    if ($timestamp === '' || empty($signatures) || !ctype_digit($timestamp)) {
        return false;
    }
    // Reject signatures older than 30 minutes to prevent replay attacks
    if (abs(time() - (int)$timestamp) > 1800) {
        return false;
    }

    $computed = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    foreach ($signatures as $sig) {
        if (hash_equals($computed, strtolower(trim($sig)))) {
            return true;
        }
    }
    return false;
}

function voiceFindLead($db, int $leadId = 0, string $phone = ''): ?array
{
    if ($leadId > 0) {
        $r = @mysqli_query($db, "SELECT * FROM leads WHERE id = $leadId LIMIT 1");
        if ($r && ($row = mysqli_fetch_assoc($r))) {
            return $row;
        }
    }
    $norm = voiceNormalizePhone($phone);
    if (strlen($norm) >= 10) {
        $esc = mysqli_real_escape_string($db, $norm);
        $r = @mysqli_query($db, "SELECT * FROM leads WHERE RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'+',''),'(',''), 10) = '$esc' OR RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(wa_number,' ',''),'-',''),'+',''),'(',''), 10) = '$esc' ORDER BY id DESC LIMIT 1");
        if ($r && ($row = mysqli_fetch_assoc($r))) {
            return $row;
        }
    }
    return null;
}

function voiceLogLeadResponse($db, int $leadId, string $channel, string $direction, string $message, string $recordedBy = 'AI Voice Agent'): void
{
    if ($leadId <= 0 || trim($message) === '') return;
    $stmt = @mysqli_prepare($db, "INSERT INTO lead_responses (lead_id, channel, direction, message, recorded_by) VALUES (?, ?, ?, ?, ?)");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'issss', $leadId, $channel, $direction, $message, $recordedBy);
        @mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
    $escMsg = mysqli_real_escape_string($db, mb_substr($message, 0, 1000));
    @mysqli_query($db, "UPDATE leads SET last_response = '$escMsg', response_count = response_count + 1 WHERE id = $leadId LIMIT 1");
}

function voiceAvailableSlots($db, string $dateStr): array
{
    $standardSlots = ['11:30 AM', '12:30 PM', '2:00 PM', '3:30 PM', '5:00 PM', '6:30 PM'];
    $maxPerSlot = 2;

    $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $dateStr);
    if (!$dt || $dt->format('Y-m-d') !== $dateStr) {
        return ['ok' => false, 'error' => 'Invalid date format. Use YYYY-MM-DD.'];
    }

    $today = new \DateTimeImmutable('today');
    if ($dt < $today) {
        return ['ok' => false, 'open' => false, 'reason' => 'Selected date is in the past. Offer upcoming open dates.', 'next_open_dates' => voiceNextOpenDates($today, 3)];
    }

    // Closed every Monday (ISO-8601 day 1 = Monday)
    if ((int)$dt->format('N') === 1) {
        return [
            'ok'              => true,
            'date'            => $dateStr,
            'day'             => 'Monday',
            'open'            => false,
            'reason'          => 'Sri Shringarr Vile Parle East showroom is closed on Mondays. Offer Tuesday to Sunday (11:00 AM to 8:00 PM IST).',
            'available_slots' => [],
            'next_open_dates' => voiceNextOpenDates($dt->modify('+1 day'), 3),
        ];
    }

    $counts = [];
    $escDate = mysqli_real_escape_string($db, $dateStr);
    if ($res = @mysqli_query($db, "SELECT slot_time, COUNT(*) cnt FROM lead_appointments WHERE appointment_date = '$escDate' AND status = 'scheduled' GROUP BY slot_time")) {
        while ($r = mysqli_fetch_assoc($res)) {
            $counts[(string)$r['slot_time']] = (int)$r['cnt'];
        }
    }

    $free = [];
    foreach ($standardSlots as $slot) {
        if (($counts[$slot] ?? 0) < $maxPerSlot) {
            $free[] = $slot;
        }
    }

    return [
        'ok'              => true,
        'date'            => $dateStr,
        'day'             => $dt->format('l'),
        'open'            => count($free) > 0,
        'store_hours'     => '11:00 AM to 8:00 PM IST (Closed Monday)',
        'available_slots' => $free,
        'next_open_dates' => count($free) === 0 ? voiceNextOpenDates($dt->modify('+1 day'), 3) : [],
    ];
}

function voiceNextOpenDates(\DateTimeImmutable $start, int $count = 3): array
{
    $out = [];
    $cur = $start;
    while (count($out) < $count) {
        if ((int)$cur->format('N') !== 1) {
            $out[] = ['date' => $cur->format('Y-m-d'), 'day' => $cur->format('l')];
        }
        $cur = $cur->modify('+1 day');
    }
    return $out;
}

function voiceFormatProduct(array $p): array
{
    $d = $p['details'] ?? [];
    $rentPrice = (float)($p['rent_price'] ?? $d['rent_price'] ?? 0);
    $salePrice = (float)($p['final_price'] ?? $d['sale_price'] ?? $p['original_sales_price'] ?? 0);
    $deposit   = (float)($d['deposit'] ?? $p['db_deposit'] ?? 0);
    $qty       = (int)($d['inventory'] ?? $d['quantity'] ?? 0);
    $slugBase  = strtolower(trim((string)preg_replace('/[^a-zA-Z0-9]+/', '-', (string)($p['name'] ?? 'bridal-item')), '-'));
    $url       = 'https://srishringarr.com/product/' . ($slugBase !== '' ? $slugBase : 'bridal-item') . '-' . (int)($p['id'] ?? 0);
    $code      = (string)($p['code'] ?? '');
    $name      = (string)($p['name'] ?? '');

    $voiceSummary = "{$name} (SKU {$code}): "
        . ($qty > 0 ? "In stock ({$qty} available). " : "Currently out of stock / booked — ask if she wants alternatives. ")
        . ($rentPrice > 0 ? 'Rent starts at ₹' . number_format($rentPrice) . ' for 3 days' : '')
        . ($deposit > 0 ? ' with ₹' . number_format($deposit) . ' refundable deposit' : '')
        . ($salePrice > 0 ? ', or buy price ₹' . number_format($salePrice) . '.' : '.');

    return [
        'id'                => (int)($p['id'] ?? 0),
        'sku'               => $code,
        'name'              => $name,
        'type'              => (string)($p['type'] ?? ''),
        'category'          => (string)($d['category_name'] ?? $d['subcategory_name'] ?? ''),
        'in_stock'          => $qty > 0,
        'stock_qty'         => $qty,
        'rent_price_3_days' => round($rentPrice),
        'sale_price'        => round($salePrice),
        'deposit'           => round($deposit),
        'url'               => $url,
        'summary_for_voice' => trim($voiceSummary),
    ];
}

// -----------------------------------------------------------------------------
// Bootstrap DB + Schema
// -----------------------------------------------------------------------------
$db = Database::getConnection('con');
if (!$db) {
    voiceJson(['ok' => false, 'error' => 'Database connection failed'], 500);
}
voiceEnsureSchema($db);
$settings = voiceGetSettings($db);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $activeProv = 'elevenlabs';
    if ($pr = @mysqli_query($db, "SELECT setting_value FROM site_settings WHERE setting_key = 'voice_active_provider' LIMIT 1")) {
        $pv = trim((string)(mysqli_fetch_row($pr)[0] ?? ''));
        if (in_array($pv, ['elevenlabs', 'sarvam'], true)) $activeProv = $pv;
    }
    voiceJson([
        'ok'                 => true,
        'service'            => 'Sri Shringarr Hybrid Voice AI Webhook',
        'version'            => '2.0',
        'active_provider'    => $activeProv,
        'providers'          => ['elevenlabs', 'sarvam'],
        'secret_configured'  => $settings['elevenlabs_webhook_secret'] !== '',
        'token_configured'   => $settings['voice_tool_token'] !== '',
        'store_hours'        => $settings['store_hours'],
        'tools'              => ['lead_context', 'lookup_product', 'check_slots', 'book_trial', 'send_whatsapp_link'],
        'post_call_events'   => ['post_call_transcription', 'post_call_audio', 'call_initiation_failure', 'sarvam_webhook'],
    ]);
}

$rawBody = (string)file_get_contents('php://input');
$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    $payload = $_POST ?: [];
}

$tool = trim((string)($_GET['tool'] ?? ''));

// =============================================================================
// 1. MID-CALL CUSTOM TOOLS (?tool=...)
// =============================================================================
if ($tool !== '') {
    if (!voiceVerifyToolToken($settings)) {
        voiceJson(['ok' => false, 'error' => 'Unauthorized: set valid X-Voice-Token or Bearer token from new_admin Voice AI Setup.'], 401);
    }

    if ($tool === 'lead_context') {
        $leadId = (int)($payload['lead_id'] ?? $_GET['lead_id'] ?? 0);
        $phone  = trim((string)($payload['phone'] ?? $_GET['phone'] ?? ''));
        $lead   = voiceFindLead($db, $leadId, $phone);
        if (!$lead) {
            voiceJson([
                'ok'            => true,
                'found'         => false,
                'message'       => 'New caller not yet in CRM. Politely ask for her name, occasion, wedding/event date, and outfit or jewellery preference.',
                'store_hours'   => $settings['store_hours'],
                'store_address' => $settings['store_address'],
                'whatsapp'      => $settings['store_phone'],
            ]);
        }

        $lid = (int)$lead['id'];
        $recent = [];
        if ($rr = @mysqli_query($db, "SELECT channel, direction, message, created_at FROM lead_responses WHERE lead_id = $lid ORDER BY id DESC LIMIT 4")) {
            while ($row = mysqli_fetch_assoc($rr)) {
                $recent[] = $row;
            }
        }
        voiceJson([
            'ok'               => true,
            'found'            => true,
            'lead_id'          => $lid,
            'name'             => (string)$lead['name'],
            'phone'            => (string)$lead['phone'],
            'location'         => (string)$lead['location'],
            'event_date'       => (string)$lead['event_date'],
            'budget'           => (string)$lead['budget'],
            'product_sku'      => (string)$lead['product_sku'],
            'subject'          => (string)$lead['subject'],
            'enquiry'          => (string)$lead['message'],
            'status'           => (string)$lead['status'],
            'last_response'    => (string)($lead['last_response'] ?? ''),
            'recent_responses' => $recent,
            'store_hours'      => $settings['store_hours'],
            'store_address'    => $settings['store_address'],
            'whatsapp'         => $settings['store_phone'],
        ]);
    }

    if ($tool === 'lookup_product') {
        $rawQuery = trim((string)($payload['sku'] ?? $payload['query'] ?? $_GET['q'] ?? ''));
        if ($rawQuery === '') {
            voiceJson(['ok' => false, 'error' => 'Provide sku or query.'], 422);
        }

        $tokens = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;|]+/', $rawQuery)), fn($t) => strlen($t) >= 2)));
        if (empty($tokens)) $tokens = [$rawQuery];

        $expanded = [];
        foreach (array_slice($tokens, 0, 4) as $tok) {
            $expanded[] = $tok;
            if (strpos($tok, '/') !== false) {
                $expanded[] = str_replace('/', '-', $tok);
                $base = trim(explode('/', $tok)[0]);
                if (strlen($base) >= 3) $expanded[] = $base;
            }
        }
        $expanded = array_values(array_unique($expanded));

        $items = [];
        $seen = [];
        try {
            $pm = new ProductModel();
            foreach (array_slice($expanded, 0, 6) as $tok) {
                $exact = $pm->getProductBySku($tok);
                if ($exact) {
                    $k = ($exact['type'] ?? '') . '_' . ($exact['id'] ?? '');
                    if (!isset($seen[$k])) {
                        $seen[$k] = true;
                        $items[] = voiceFormatProduct($exact);
                    }
                }
                if (count($items) >= 4) break;

                $list = $pm->getProducts(['search' => $tok, 'limit' => 3]);
                foreach ($list as $row) {
                    $k = ($row['type'] ?? '') . '_' . ($row['id'] ?? '');
                    if (isset($seen[$k])) continue;
                    $seen[$k] = true;
                    $items[] = voiceFormatProduct($row);
                    if (count($items) >= 4) break 2;
                }
            }
        } catch (\Throwable $e) {
            voiceJson(['ok' => false, 'error' => 'Catalog lookup failed: ' . $e->getMessage()], 500);
        }

        voiceJson([
            'ok'      => true,
            'query'   => $rawQuery,
            'count'   => count($items),
            'items'   => $items,
            'message' => count($items) > 0
                ? 'Share exact rent/buy prices and stock clearly in conversational language.'
                : 'No exact product matched that code. Offer to share matching options on WhatsApp and invite her to the Vile Parle showroom trial.',
        ]);
    }

    if ($tool === 'check_slots') {
        $dateStr = trim((string)($payload['date'] ?? $_GET['date'] ?? date('Y-m-d', strtotime('+1 day'))));
        voiceJson(voiceAvailableSlots($db, $dateStr));
    }

    if ($tool === 'book_trial') {
        $name    = trim((string)($payload['name'] ?? 'Guest Bride'));
        $phone   = trim((string)($payload['phone'] ?? ''));
        $dateStr = trim((string)($payload['date'] ?? ''));
        $slot    = trim((string)($payload['slot_time'] ?? $payload['slot'] ?? '3:30 PM'));
        $type    = in_array(($payload['appointment_type'] ?? ''), ['studio_trial', 'video_call'], true) ? $payload['appointment_type'] : 'studio_trial';
        $sku     = trim((string)($payload['product_sku'] ?? ''));
        $notes   = trim((string)($payload['notes'] ?? 'Booked via AI Voice Concierge'));
        $leadId  = (int)($payload['lead_id'] ?? 0);

        if ($phone === '') {
            voiceJson(['ok' => false, 'error' => 'Customer phone number is required to confirm a trial booking.'], 422);
        }
        $slotCheck = voiceAvailableSlots($db, $dateStr);
        if (empty($slotCheck['ok']) || empty($slotCheck['open'])) {
            voiceJson([
                'ok'              => false,
                'reason'          => $slotCheck['reason'] ?? 'Selected date is unavailable.',
                'next_open_dates' => $slotCheck['next_open_dates'] ?? [],
            ], 409);
        }

        $lead = voiceFindLead($db, $leadId, $phone);
        if ($lead) {
            $leadId = (int)$lead['id'];
            if ($name === 'Guest Bride' && !empty($lead['name'])) {
                $name = (string)$lead['name'];
            }
        } else {
            $stmtL = @mysqli_prepare($db, "INSERT INTO leads (name, phone, source, subject, product_sku, status, priority, notes) VALUES (?, ?, 'studio_trial', 'AI Voice Trial Booking', ?, 'trial_scheduled', 'high', ?)");
            if ($stmtL) {
                mysqli_stmt_bind_param($stmtL, 'ssss', $name, $phone, $sku, $notes);
                @mysqli_stmt_execute($stmtL);
                $leadId = (int)mysqli_insert_id($db);
                mysqli_stmt_close($stmtL);
            }
        }

        $stmtA = @mysqli_prepare($db, "INSERT INTO lead_appointments (lead_id, customer_name, customer_phone, appointment_type, appointment_date, slot_time, product_sku, notes, status, source) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'scheduled', 'ai_voice')");
        $apptId = 0;
        if ($stmtA) {
            mysqli_stmt_bind_param($stmtA, 'isssssss', $leadId, $name, $phone, $type, $dateStr, $slot, $sku, $notes);
            @mysqli_stmt_execute($stmtA);
            $apptId = (int)mysqli_insert_id($db);
            mysqli_stmt_close($stmtA);
        }

        if ($leadId > 0) {
            $fuEsc = mysqli_real_escape_string($db, "$dateStr $slot");
            @mysqli_query($db, "UPDATE leads SET status = 'trial_scheduled', priority = 'high', next_followup_at = '$fuEsc' WHERE id = $leadId LIMIT 1");
            $label = $type === 'video_call' ? 'Video Consultation' : 'Vile Parle Studio Trial';
            voiceLogLeadResponse($db, $leadId, 'studio_visit', 'outbound', "Booked {$label} for {$dateStr} at {$slot}" . ($sku !== '' ? " (SKU: {$sku})" : '') . ($notes !== '' ? " — {$notes}" : ''), 'AI Voice Agent');
        }

        voiceJson([
            'ok'             => true,
            'appointment_id' => $apptId,
            'lead_id'        => $leadId,
            'date'           => $dateStr,
            'slot_time'      => $slot,
            'type'           => $type,
            'store_address'  => $settings['store_address'],
            'whatsapp'       => $settings['store_phone'],
            'confirmation'   => "Confirmed {$name}'s " . ($type === 'video_call' ? 'video call' : 'Vile Parle East showroom trial') . " on {$dateStr} at {$slot}.",
        ]);
    }

    if ($tool === 'send_whatsapp_link') {
        $phone   = trim((string)($payload['phone'] ?? ''));
        $leadId  = (int)($payload['lead_id'] ?? 0);
        $message = trim((string)($payload['message'] ?? ''));
        if ($message === '') {
            $message = 'Thank you for speaking with Sri Shringarr Fashion Studio! Visit us at Vile Parle East, Mumbai (Tue-Sun, 11 AM - 8 PM, Closed Monday) or browse at https://srishringarr.com';
        }
        $lead = voiceFindLead($db, $leadId, $phone);
        if ($lead) {
            voiceLogLeadResponse($db, (int)$lead['id'], 'whatsapp', 'outbound', '[Queued via AI Call] ' . $message, 'AI Voice Agent');
        }
        $digits = preg_replace('/\D+/', '', $phone ?: ($lead['phone'] ?? ''));
        if (strlen($digits) === 10) $digits = '91' . $digits;
        $waUrl = $digits !== '' ? ('https://wa.me/' . $digits . '?text=' . rawurlencode($message)) : '';

        voiceJson([
            'ok'      => true,
            'logged'  => (bool)$lead,
            'wa_url'  => $waUrl,
            'message' => 'WhatsApp follow-up message saved to CRM timeline for instant sending.',
        ]);
    }

    voiceJson(['ok' => false, 'error' => "Unknown tool: {$tool}"], 400);
}

// =============================================================================
// 1B. SARVAM AI SAMVAAD POST-CALL WEBHOOK (?provider=sarvam)
// =============================================================================
$providerParam = strtolower(trim((string)($_GET['provider'] ?? '')));
if ($providerParam === 'sarvam') {
    if (!voiceVerifyToolToken($settings)) {
        voiceJson(['ok' => false, 'error' => 'Unauthorized Sarvam webhook. Provide valid X-Voice-Token header.'], 401);
    }

    $convIdRaw = (string)($payload['interaction_id'] ?? $payload['attempt_id'] ?? $payload['conversation_id'] ?? $payload['call_id'] ?? ('sarvam_' . time()));
    $convIdSafe = preg_replace('/[^a-zA-Z0-9_-]/', '', $convIdRaw);
    if ($convIdSafe === '') $convIdSafe = 'sarvam_' . time();

    $agentId = trim((string)($payload['app_id'] ?? $payload['agent_id'] ?? 'sarvam_samvaad'));
    $rawPhone = trim((string)($payload['user_phone_number'] ?? $payload['customer_phone'] ?? $payload['to_number'] ?? $payload['phone'] ?? ''));
    $callerPhone = voiceNormalizePhone($rawPhone) !== '' ? $rawPhone : '';
    $direction = in_array(strtolower((string)($payload['direction'] ?? 'outbound')), ['inbound', 'outbound'], true)
        ? strtolower((string)($payload['direction'] ?? 'outbound')) : 'outbound';
    $statusRaw = strtolower(trim((string)($payload['status'] ?? $payload['call_status'] ?? 'completed')));
    $status = in_array($statusRaw, ['failed', 'no_answer', 'busy', 'cancelled', 'missed'], true) ? 'failed' : 'completed';
    $durationSecs = (int)round((float)($payload['duration_secs'] ?? $payload['duration'] ?? $payload['call_duration_secs'] ?? 0));
    $summary = trim((string)($payload['summary'] ?? $payload['transcript_summary'] ?? ''));
    $failureReason = $status === 'failed' ? trim((string)($payload['failure_reason'] ?? $payload['error'] ?? $statusRaw)) : '';

    $transcriptText = '';
    if (is_string($payload['transcript'] ?? null)) {
        $transcriptText = trim($payload['transcript']);
    } elseif (is_array($payload['transcript'] ?? null)) {
        $tLines = [];
        foreach ($payload['transcript'] as $turn) {
            if (!is_array($turn)) continue;
            $role = in_array(strtolower((string)($turn['role'] ?? $turn['speaker'] ?? '')), ['agent', 'assistant', 'bot'], true) ? 'Agent' : 'Customer';
            $txt = trim((string)($turn['message'] ?? $turn['text'] ?? ''));
            if ($txt !== '') $tLines[] = "{$role}: {$txt}";
        }
        $transcriptText = implode("\n", $tLines);
    }
    $transcriptJson = json_encode($payload['transcript'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $leadId = (int)($payload['lead_id'] ?? $payload['user_config']['lead_id'] ?? 0);
    $lead = voiceFindLead($db, $leadId, $callerPhone);
    $resolvedLeadId = $lead ? (int)$lead['id'] : 0;

    // Optional HTTPS recording download into protected storage
    $audioFile = '';
    $audioBytes = 0;
    $recUrl = trim((string)($payload['recording_url'] ?? $payload['audio_url'] ?? ''));
    if ($recUrl !== '' && stripos($recUrl, 'https://') === 0 && function_exists('curl_init')) {
        $ch = curl_init($recUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $bin = curl_exec($ch);
        $hc  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        if ($hc === 200 && is_string($bin) && strlen($bin) > 100 && strlen($bin) <= 25 * 1024 * 1024) {
            $ext = (stripos($recUrl, '.wav') !== false) ? '.wav' : '.mp3';
            $audioFile = $convIdSafe . $ext;
            @file_put_contents(voiceEnsureStorageDir() . '/' . $audioFile, $bin, LOCK_EX);
            $audioBytes = strlen($bin);
        }
    }

    $rawTrim = mb_substr($rawBody, 0, 65000);
    $stmt = @mysqli_prepare($db, "INSERT INTO lead_calls (lead_id, provider, conversation_id, agent_id, caller_phone, direction, status, duration_secs, summary, transcript_text, transcript_json, audio_file, audio_bytes, failure_reason, raw_payload)
        VALUES (?, 'sarvam', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            lead_id = IF(VALUES(lead_id) > 0, VALUES(lead_id), lead_id),
            provider = 'sarvam',
            status = VALUES(status),
            duration_secs = IF(VALUES(duration_secs) > 0, VALUES(duration_secs), duration_secs),
            summary = IF(VALUES(summary) != '', VALUES(summary), summary),
            transcript_text = IF(VALUES(transcript_text) != '', VALUES(transcript_text), transcript_text),
            transcript_json = IF(VALUES(transcript_json) != '', VALUES(transcript_json), transcript_json),
            audio_file = IF(VALUES(audio_file) != '', VALUES(audio_file), audio_file),
            audio_bytes = IF(VALUES(audio_bytes) > 0, VALUES(audio_bytes), audio_bytes),
            failure_reason = VALUES(failure_reason),
            raw_payload = VALUES(raw_payload)");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'isssssissssiss', $resolvedLeadId, $convIdSafe, $agentId, $callerPhone, $direction, $status, $durationSecs, $summary, $transcriptText, $transcriptJson, $audioFile, $audioBytes, $failureReason, $rawTrim);
        @mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    if ($resolvedLeadId > 0) {
        $durLabel = $durationSecs > 0 ? sprintf('%dm %02ds', intdiv($durationSecs, 60), $durationSecs % 60) : 'short call';
        $logMsg = $status === 'failed'
            ? "[Sarvam AI Call Failed] {$failureReason}"
            : "[Sarvam AI Call · {$durLabel}] " . ($summary !== '' ? $summary : 'Call completed — view transcript & audio in Voice AI Studio.');
        voiceLogLeadResponse($db, $resolvedLeadId, 'call', $direction, $logMsg, 'Sarvam AI Agent');
    }

    $savedCallId = (int)(mysqli_fetch_row(@mysqli_query($db, "SELECT id FROM lead_calls WHERE conversation_id = '$convIdSafe' LIMIT 1"))[0] ?? 0);
    if ($savedCallId > 0 && $status === 'completed') {
        @voiceAutoAnalyzeAndCreateTodos($db, $savedCallId, $resolvedLeadId, $transcriptText, $summary);
    }

    voiceJson([
        'ok'              => true,
        'provider'        => 'sarvam',
        'conversation_id' => $convIdSafe,
        'lead_id'         => $resolvedLeadId,
        'call_id'         => $savedCallId,
        'audio_saved'     => $audioBytes > 0,
    ]);
}

// =============================================================================
// 2. ELEVENLABS POST-CALL WEBHOOKS (Signature Verified)
// =============================================================================
$sigValid = voiceVerifyElevenLabsSignature($rawBody, $settings['elevenlabs_webhook_secret']);
$tokValid = voiceVerifyToolToken($settings);

if (!$sigValid && !$tokValid) {
    voiceJson(['ok' => false, 'error' => 'Unauthorized webhook request. Configure ElevenLabs Webhook Secret or Tool Token in new_admin Voice AI Setup.'], 401);
}

$eventType = trim((string)($payload['type'] ?? ''));
$data      = is_array($payload['data'] ?? null) ? $payload['data'] : [];
$convId    = trim((string)($data['conversation_id'] ?? $payload['conversation_id'] ?? ''));
$convIdSafe = preg_replace('/[^a-zA-Z0-9_-]/', '', $convId);

if ($convIdSafe === '') {
    voiceJson(['ok' => false, 'error' => 'Missing conversation_id'], 422);
}

$agentId = trim((string)($data['agent_id'] ?? ''));
$dynVars = $data['conversation_initiation_client_data']['dynamic_variables'] ?? [];
if (!is_array($dynVars)) $dynVars = [];

$leadId = (int)($dynVars['lead_id'] ?? $data['metadata']['lead_id'] ?? $payload['lead_id'] ?? 0);
$rawCaller = trim((string)(
    $data['metadata']['phone_call']['external_number']
    ?? $dynVars['customer_phone']
    ?? $dynVars['phone']
    ?? ''
));
$callerPhone = voiceNormalizePhone($rawCaller) !== '' ? $rawCaller : '';
$direction = trim((string)($data['metadata']['phone_call']['direction'] ?? 'outbound'));
if (!in_array($direction, ['inbound', 'outbound'], true)) $direction = 'outbound';

$lead = voiceFindLead($db, $leadId, $callerPhone);
$resolvedLeadId = $lead ? (int)$lead['id'] : 0;

if ($eventType === 'post_call_transcription') {
    $transcriptArr = is_array($data['transcript'] ?? null) ? $data['transcript'] : [];
    $lines = [];
    foreach ($transcriptArr as $turn) {
        if (!is_array($turn)) continue;
        $role = strtolower((string)($turn['role'] ?? 'speaker')) === 'agent' ? 'Agent' : 'Customer';
        $txt  = trim((string)($turn['message'] ?? ''));
        if ($txt !== '') {
            $lines[] = "{$role}: {$txt}";
        }
    }
    $transcriptText = implode("\n", $lines);
    $transcriptJson = json_encode($transcriptArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $summary = trim((string)($data['analysis']['transcript_summary'] ?? ''));
    $evalJson = json_encode($data['analysis']['evaluation_criteria_results'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $durationSecs = (int)round((float)($data['metadata']['call_duration_secs'] ?? 0));
    $rawPayloadTrim = mb_substr($rawBody, 0, 65000);

    // If caller phone is known but not yet in CRM, auto-create lead cleanly
    if ($resolvedLeadId === 0 && strlen(voiceNormalizePhone($callerPhone)) >= 10) {
        $autoName = trim((string)($dynVars['customer_name'] ?? 'AI Voice Caller'));
        $autoSubj = $direction === 'inbound' ? 'Inbound AI Voice Call' : 'AI Voice Call Follow-up';
        $stmtNew = @mysqli_prepare($db, "INSERT INTO leads (name, phone, source, subject, message, status, priority) VALUES (?, ?, 'manual', ?, ?, 'contacted', 'normal')");
        if ($stmtNew) {
            $msgInit = $summary !== '' ? $summary : 'Caller connected with Sri Shringarr AI Voice Concierge.';
            mysqli_stmt_bind_param($stmtNew, 'ssss', $autoName, $callerPhone, $autoSubj, $msgInit);
            @mysqli_stmt_execute($stmtNew);
            $resolvedLeadId = (int)mysqli_insert_id($db);
            mysqli_stmt_close($stmtNew);
        }
    }

    $stmt = @mysqli_prepare($db, "INSERT INTO lead_calls (lead_id, conversation_id, agent_id, caller_phone, direction, status, duration_secs, summary, transcript_text, transcript_json, evaluation_json, raw_payload)
        VALUES (?, ?, ?, ?, ?, 'completed', ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            lead_id = IF(VALUES(lead_id) > 0, VALUES(lead_id), lead_id),
            agent_id = IF(VALUES(agent_id) != '', VALUES(agent_id), agent_id),
            caller_phone = IF(VALUES(caller_phone) != '', VALUES(caller_phone), caller_phone),
            status = 'completed',
            duration_secs = VALUES(duration_secs),
            summary = VALUES(summary),
            transcript_text = VALUES(transcript_text),
            transcript_json = VALUES(transcript_json),
            evaluation_json = VALUES(evaluation_json),
            raw_payload = VALUES(raw_payload)");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'issssisssss', $resolvedLeadId, $convIdSafe, $agentId, $callerPhone, $direction, $durationSecs, $summary, $transcriptText, $transcriptJson, $evalJson, $rawPayloadTrim);
        @mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    if ($resolvedLeadId > 0) {
        $durLabel = $durationSecs > 0 ? sprintf('%dm %02ds', intdiv($durationSecs, 60), $durationSecs % 60) : 'short call';
        $logMsg = "[AI Voice Call · {$durLabel}] " . ($summary !== '' ? $summary : 'Call completed — view full transcript & recording in Calls section.');
        voiceLogLeadResponse($db, $resolvedLeadId, 'call', $direction, $logMsg, 'AI Voice Agent');
        if ($summary !== '') {
            $sumEsc = mysqli_real_escape_string($db, mb_substr($summary, 0, 250));
            @mysqli_query($db, "UPDATE leads SET ai_summary = '$sumEsc', status = IF(status = 'new', 'contacted', status) WHERE id = $resolvedLeadId LIMIT 1");
        }
    }

    // Automatically refine next steps, extract city/budget/event_date & create AI To-Dos with Gemini
    $savedCallId = (int)(mysqli_fetch_row(@mysqli_query($db, "SELECT id FROM lead_calls WHERE conversation_id = '$convIdSafe' LIMIT 1"))[0] ?? 0);
    if ($savedCallId > 0) {
        @voiceAutoAnalyzeAndCreateTodos($db, $savedCallId, $resolvedLeadId, $transcriptText, $summary);
    }

    voiceJson(['ok' => true, 'event' => 'post_call_transcription', 'conversation_id' => $convIdSafe, 'lead_id' => $resolvedLeadId, 'call_id' => $savedCallId]);
}

if ($eventType === 'post_call_audio') {
    $b64 = (string)($data['full_audio'] ?? '');
    if ($b64 === '') {
        voiceJson(['ok' => false, 'error' => 'Missing full_audio base64 payload'], 422);
    }
    $audioBytes = base64_decode($b64, true);
    if ($audioBytes === false || strlen($audioBytes) < 100 || strlen($audioBytes) > 25 * 1024 * 1024) {
        voiceJson(['ok' => false, 'error' => 'Invalid audio payload size or encoding'], 422);
    }

    $storageDir = voiceEnsureStorageDir();
    $fileName = $convIdSafe . '.mp3';
    $destPath = $storageDir . '/' . $fileName;
    if (@file_put_contents($destPath, $audioBytes, LOCK_EX) === false) {
        voiceJson(['ok' => false, 'error' => 'Failed to persist audio recording'], 500);
    }
    $byteLen = strlen($audioBytes);

    $stmt = @mysqli_prepare($db, "INSERT INTO lead_calls (lead_id, conversation_id, agent_id, caller_phone, direction, status, audio_file, audio_bytes)
        VALUES (?, ?, ?, ?, ?, 'completed', ?, ?)
        ON DUPLICATE KEY UPDATE
            lead_id = IF(VALUES(lead_id) > 0, VALUES(lead_id), lead_id),
            audio_file = VALUES(audio_file),
            audio_bytes = VALUES(audio_bytes)");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'isssssi', $resolvedLeadId, $convIdSafe, $agentId, $callerPhone, $direction, $fileName, $byteLen);
        @mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    voiceJson(['ok' => true, 'event' => 'post_call_audio', 'conversation_id' => $convIdSafe, 'audio_bytes' => $byteLen, 'lead_id' => $resolvedLeadId]);
}

if ($eventType === 'call_initiation_failure') {
    $reason = trim((string)($data['failure_reason'] ?? $data['error'] ?? 'No answer / busy'));
    $stmt = @mysqli_prepare($db, "INSERT INTO lead_calls (lead_id, conversation_id, agent_id, caller_phone, direction, status, failure_reason)
        VALUES (?, ?, ?, ?, ?, 'failed', ?)
        ON DUPLICATE KEY UPDATE
            status = 'failed',
            failure_reason = VALUES(failure_reason)");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'isssss', $resolvedLeadId, $convIdSafe, $agentId, $callerPhone, $direction, $reason);
        @mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
    if ($resolvedLeadId > 0) {
        voiceLogLeadResponse($db, $resolvedLeadId, 'call', 'outbound', "[AI Call Failed / Unanswered] {$reason}", 'AI Voice Agent');
    }
    voiceJson(['ok' => true, 'event' => 'call_initiation_failure', 'conversation_id' => $convIdSafe, 'lead_id' => $resolvedLeadId]);
}

voiceJson(['ok' => true, 'ignored_event' => $eventType, 'conversation_id' => $convIdSafe]);
