<?php
/**
 * admin.php — Admin data API
 * GET/POST /api/admin?action=leads|updateStatus|updateNotes|updateValue|deleteLead|settings|saveSettings
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: https://insulationcontractorhouston.com');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../ich_config.php';

// ── Helpers ───────────────────────────────────────────────────────────────────

function json_out(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function get_pdo(): PDO {
    return new PDO(
        'mysql:host=' . ICH_DB_HOST . ';dbname=' . ICH_DB_NAME . ';charset=utf8mb4',
        ICH_DB_USER,
        ICH_DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
    );
}

// ── JWT auth (same decode logic as auth.php) ──────────────────────────────────

function base64url_decode(string $data): string {
    return base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4));
}

function require_auth(): array {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
        json_out(['error' => 'Authentication required'], 401);
    }
    $token  = $m[1];
    $parts  = explode('.', $token);
    if (count($parts) !== 3) { json_out(['error' => 'Invalid token'], 401); }
    [$hdr, $body, $sig] = $parts;
    $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "$hdr.$body", ICH_JWT_SECRET, true)), '+/', '-_'), '=');
    if (!hash_equals($expected, $sig)) { json_out(['error' => 'Invalid token signature'], 401); }
    $payload = json_decode(base64url_decode($body), true);
    if (!is_array($payload) || !isset($payload['exp']) || $payload['exp'] < time()) {
        json_out(['error' => 'Token expired'], 401);
    }
    return $payload;
}

// ── Constants ─────────────────────────────────────────────────────────────────

const ALLOWED_STATUSES = ['new', 'contacted', 'scheduled', 'completed', 'cancelled'];

// ── Route ─────────────────────────────────────────────────────────────────────

$action = trim((string)($_GET['action'] ?? ''));
$method = $_SERVER['REQUEST_METHOD'];

// ── Public: settings GET ──────────────────────────────────────────────────────

if ($action === 'settings' && $method === 'GET') {
    try {
        $pdo  = get_pdo();
        $stmt = $pdo->query('SELECT setting_key, setting_value FROM site_settings');
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        json_out($rows ?: (object)[]);
    } catch (PDOException $e) {
        error_log('[admin] settings GET error: ' . $e->getMessage());
        json_out((object)[]);
    }
}

// ── All other actions require auth ────────────────────────────────────────────

$auth = require_auth();

// ── leads — return all leads newest-first ─────────────────────────────────────

if ($action === 'leads') {
    try {
        $pdo  = get_pdo();
        $stmt = $pdo->query(
            'SELECT lead_id, name, phone, email, zip, city, service, type, status,
                    notes, page_url, location_data, value, submitted_at
             FROM leads ORDER BY submitted_at DESC, id DESC LIMIT 2000'
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        json_out($rows);
    } catch (PDOException $e) {
        error_log('[admin] leads error: ' . $e->getMessage());
        json_out(['error' => 'Database unavailable'], 503);
    }
}

// ── updateStatus ──────────────────────────────────────────────────────────────

if ($action === 'updateStatus') {
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $leadId = trim((string)($body['leadId'] ?? ''));
    $status = trim((string)($body['status'] ?? ''));

    if (!$leadId) { json_out(['error' => 'leadId required'], 400); }
    if (!in_array($status, ALLOWED_STATUSES, true)) { json_out(['error' => 'Invalid status'], 400); }

    try {
        $pdo  = get_pdo();
        $stmt = $pdo->prepare('UPDATE leads SET status = ? WHERE lead_id = ?');
        $stmt->execute([$status, $leadId]);
        json_out(['success' => true]);
    } catch (PDOException $e) {
        error_log('[admin] updateStatus error: ' . $e->getMessage());
        json_out(['error' => 'Database unavailable'], 503);
    }
}

// ── updateNotes ───────────────────────────────────────────────────────────────

if ($action === 'updateNotes') {
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $leadId = trim((string)($body['leadId'] ?? ''));
    $notes  = mb_substr((string)($body['notes'] ?? ''), 0, 5000);

    if (!$leadId) { json_out(['error' => 'leadId required'], 400); }

    try {
        $pdo  = get_pdo();
        $stmt = $pdo->prepare('UPDATE leads SET notes = ? WHERE lead_id = ?');
        $stmt->execute([$notes, $leadId]);
        json_out(['success' => true]);
    } catch (PDOException $e) {
        error_log('[admin] updateNotes error: ' . $e->getMessage());
        json_out(['error' => 'Database unavailable'], 503);
    }
}

// ── updateValue ───────────────────────────────────────────────────────────────

if ($action === 'updateValue') {
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $leadId = trim((string)($body['leadId'] ?? ''));
    $value  = max(0, (float)($body['value'] ?? 0));

    if (!$leadId) { json_out(['error' => 'leadId required'], 400); }

    try {
        $pdo  = get_pdo();
        $stmt = $pdo->prepare('UPDATE leads SET value = ? WHERE lead_id = ?');
        $stmt->execute([$value, $leadId]);
        json_out(['success' => true]);
    } catch (PDOException $e) {
        error_log('[admin] updateValue error: ' . $e->getMessage());
        json_out(['error' => 'Database unavailable'], 503);
    }
}

// ── deleteLead ────────────────────────────────────────────────────────────────

if ($action === 'deleteLead') {
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $leadId = trim((string)($body['leadId'] ?? ''));

    if (!$leadId) { json_out(['error' => 'leadId required'], 400); }

    try {
        $pdo  = get_pdo();
        $stmt = $pdo->prepare('DELETE FROM leads WHERE lead_id = ?');
        $stmt->execute([$leadId]);
        json_out(['success' => true]);
    } catch (PDOException $e) {
        error_log('[admin] deleteLead error: ' . $e->getMessage());
        json_out(['error' => 'Database unavailable'], 503);
    }
}

// ── saveSettings ──────────────────────────────────────────────────────────────

if ($action === 'saveSettings') {
    $body          = json_decode(file_get_contents('php://input'), true) ?? [];
    $allowed_keys  = ['phone', 'email', 'address', 'hours'];

    try {
        $pdo  = get_pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO site_settings (setting_key, setting_value)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        foreach ($allowed_keys as $key) {
            if (isset($body[$key])) {
                $stmt->execute([$key, mb_substr((string)$body[$key], 0, 1000)]);
            }
        }
        json_out(['success' => true]);
    } catch (PDOException $e) {
        error_log('[admin] saveSettings error: ' . $e->getMessage());
        json_out(['error' => 'Database unavailable'], 503);
    }
}

json_out(['error' => 'Unknown action'], 400);
