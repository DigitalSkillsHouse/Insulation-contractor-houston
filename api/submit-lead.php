<?php
/**
 * submit-lead.php — Lead capture endpoint (MySQL, PHP replacement for Vercel edge function)
 * POST /api/submit-lead
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: https://insulationcontractorhouston.com');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit; }

require_once __DIR__ . '/../ich_config.php';

// ── Helpers ──────────────────────────────────────────────────────────────────

function clean(string $val, int $max): string {
    return mb_substr(trim($val), 0, $max);
}

function phone_valid(string $phone): bool {
    if ($phone === '') return true;
    $digits = preg_replace('/\D/', '', $phone);
    return strlen($digits) === 10 || (strlen($digits) === 11 && $digits[0] === '1');
}

function zip_valid(string $zip): bool {
    if ($zip === '') return true;
    return (bool) preg_match('/^\d{5}$/', $zip);
}

function json_out(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function generate_id(): string {
    return 'ICH-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
}

// ── Rate limiting (per IP, in-process only — shared hosting restarts between requests) ──

function get_client_ip(): string {
    foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) {
            return trim(explode(',', $_SERVER[$k])[0]);
        }
    }
    return 'unknown';
}

// ── Parse request ─────────────────────────────────────────────────────────────

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) { json_out(['error' => 'Invalid JSON'], 400); }

// Honeypot
if (!empty($body['_hp'])) { json_out(['success' => true]); }

// ── Field extraction ──────────────────────────────────────────────────────────

$ALLOWED_TYPES = ['Form Submission', 'Calculator', 'Phone Call Click'];

$name_val  = clean((string)($body['name']  ?? ''), 255);
$phone_val = clean((string)($body['phone'] ?? ''), 50);
$zip_val   = clean((string)($body['zip']   ?? ''), 20);
$raw_type  = clean((string)($body['type']  ?? ''), 50);
$lead_type = in_array($raw_type, $ALLOWED_TYPES, true) ? $raw_type : 'Form Submission';
$is_call   = $lead_type === 'Phone Call Click';

// Validation
if (!$name_val && !$phone_val && !$is_call) { json_out(['error' => 'Name or phone required'], 422); }
if (mb_strlen($name_val) > 100) { json_out(['error' => 'Name is too long. Please use 100 characters or fewer.'], 422); }
if (!$is_call && !phone_valid($phone_val)) { json_out(['error' => 'Enter a valid 10-digit phone number.'], 422); }
if (!zip_valid($zip_val)) { json_out(['error' => 'Enter a valid 5-digit ZIP code.'], 422); }

// ── Build payload ─────────────────────────────────────────────────────────────

$lead_id = generate_id();
$now     = gmdate('Y-m-d H:i:s');
$ip      = get_client_ip();

// Best-effort city from Cloudflare headers (if CDN is enabled)
$ip_city    = clean((string)($_SERVER['HTTP_CF_IPCITY'] ?? ''), 100);
$ip_country = clean((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''), 10);

$location_data = null;
if ($ip_city !== '') {
    $location_data = json_encode([
        'source'  => 'IP (approximate)',
        'city'    => $ip_city,
        'country' => $ip_country ?: null,
    ]);
}

$notes_raw = '';
if (isset($body['notes']) && is_string($body['notes'])) $notes_raw = $body['notes'];
elseif (isset($body['message']) && is_string($body['message'])) $notes_raw = $body['message'];

$payload = [
    'lead_id'       => $lead_id,
    'name'          => $name_val ?: ($is_call ? 'Phone Caller (Click-to-Call)' : 'Anonymous'),
    'phone'         => $is_call ? '' : $phone_val,
    'email'         => clean((string)($body['email']   ?? ''), 255),
    'zip'           => $zip_val,
    'city'          => clean((string)($body['city']    ?? ''), 100) ?: $ip_city,
    'service'       => clean((string)($body['service'] ?? ''), 100) ?: ($is_call ? 'Phone Inquiry' : 'Attic Insulation'),
    'type'          => $lead_type,
    'status'        => 'new',
    'notes'         => mb_substr(trim($notes_raw), 0, 5000),
    'page_url'      => clean((string)($body['pageUrl'] ?? ''), 2000),
    'submitted_at'  => $now,
    'location_data' => $location_data,
];

// ── Save to MySQL ─────────────────────────────────────────────────────────────

try {
    $pdo = new PDO(
        'mysql:host=' . ICH_DB_HOST . ';dbname=' . ICH_DB_NAME . ';charset=utf8mb4',
        ICH_DB_USER,
        ICH_DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
    );

    $stmt = $pdo->prepare(
        'INSERT INTO leads
         (lead_id, name, phone, email, zip, city, service, type, status, notes, page_url, location_data, submitted_at)
         VALUES
         (:lead_id, :name, :phone, :email, :zip, :city, :service, :type, :status, :notes, :page_url, :location_data, :submitted_at)'
    );
    $stmt->execute($payload);

    json_out(['success' => true, 'id' => $lead_id]);

} catch (PDOException $e) {
    error_log('[submit-lead] DB error: ' . $e->getMessage());
    json_out(['error' => 'Database service unavailable'], 503);
}
