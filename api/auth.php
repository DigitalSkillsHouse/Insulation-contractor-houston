<?php
/**
 * auth.php — Admin authentication endpoint
 * POST /api/auth  { action: signIn|getUser|signOut|updateAccount }
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: https://insulationcontractorhouston.com');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit; }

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

// ── JWT (HS256, no library needed) ────────────────────────────────────────────

function jwt_encode(array $payload): string {
    $header  = base64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $body    = base64url_encode(json_encode($payload));
    $sig     = base64url_encode(hash_hmac('sha256', "$header.$body", ICH_JWT_SECRET, true));
    return "$header.$body.$sig";
}

function jwt_decode(string $token): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    [$header, $body, $sig] = $parts;
    $expected = base64url_encode(hash_hmac('sha256', "$header.$body", ICH_JWT_SECRET, true));
    if (!hash_equals($expected, $sig)) return null;
    $payload = json_decode(base64url_decode($body), true);
    if (!is_array($payload)) return null;
    if (isset($payload['exp']) && $payload['exp'] < time()) return null;
    return $payload;
}

function base64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode(string $data): string {
    return base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4));
}

function issue_token(array $user): string {
    return jwt_encode([
        'sub'   => (string) $user['id'],
        'email' => $user['email'],
        'role'  => 'admin',
        'iat'   => time(),
        'exp'   => time() + ICH_TOKEN_TTL,
    ]);
}

// ── Request body ──────────────────────────────────────────────────────────────

$raw  = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) { json_out(['error' => 'Invalid JSON'], 400); }

$action = trim((string)($body['action'] ?? ''));

// ── Action: signIn ────────────────────────────────────────────────────────────

if ($action === 'signIn') {
    $email    = strtolower(trim((string)($body['email']    ?? '')));
    $password = (string)($body['password'] ?? '');

    if (!$email || !$password) { json_out(['error' => 'Email and password required'], 400); }

    try {
        $pdo  = get_pdo();
        $stmt = $pdo->prepare('SELECT id, email, password_hash, role FROM admin_users WHERE email = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('[auth] signIn DB error: ' . $e->getMessage());
        json_out(['error' => 'Database unavailable'], 503);
    }

    if (!$user || !password_verify($password, $user['password_hash'])) {
        json_out(['error' => 'Invalid email or password'], 401);
    }

    $token = issue_token($user);

    json_out([
        'session' => [
            'access_token' => $token,
            'user' => ['id' => $user['id'], 'email' => $user['email'], 'role' => $user['role']],
        ]
    ]);
}

// ── Action: getUser ───────────────────────────────────────────────────────────

if ($action === 'getUser') {
    $token = trim((string)($body['token'] ?? ''));
    if (!$token) { json_out(['error' => 'Token required'], 400); }

    $payload = jwt_decode($token);
    if (!$payload) { json_out(['error' => 'Invalid or expired token'], 401); }

    // Re-verify the user still exists and is active
    try {
        $pdo  = get_pdo();
        $stmt = $pdo->prepare('SELECT id, email, role FROM admin_users WHERE id = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$payload['sub']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('[auth] getUser DB error: ' . $e->getMessage());
        json_out(['error' => 'Database unavailable'], 503);
    }

    if (!$user) { json_out(['error' => 'User not found'], 401); }

    json_out(['user' => ['id' => $user['id'], 'email' => $user['email'], 'role' => $user['role']]]);
}

// ── Action: signOut ───────────────────────────────────────────────────────────

if ($action === 'signOut') {
    // Stateless JWT — nothing to revoke server-side. Client clears the token.
    json_out(['success' => true]);
}

// ── Action: updateAccount ─────────────────────────────────────────────────────

if ($action === 'updateAccount') {
    $token           = trim((string)($body['token']           ?? ''));
    $current_pass    = (string)($body['currentPassword'] ?? '');
    $new_email       = strtolower(trim((string)($body['newEmail']       ?? '')));
    $new_password    = (string)($body['newPassword']    ?? '');

    if (!$token)        { json_out(['error' => 'Not authenticated'], 401); }
    if (!$current_pass) { json_out(['error' => 'Current password required'], 400); }

    $payload = jwt_decode($token);
    if (!$payload)      { json_out(['error' => 'Invalid or expired token'], 401); }

    try {
        $pdo  = get_pdo();
        $stmt = $pdo->prepare('SELECT id, email, password_hash FROM admin_users WHERE id = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$payload['sub']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('[auth] updateAccount DB error: ' . $e->getMessage());
        json_out(['error' => 'Database unavailable'], 503);
    }

    if (!$user || !password_verify($current_pass, $user['password_hash'])) {
        json_out(['error' => 'Current password is incorrect'], 401);
    }

    $fields = [];
    $params = [];

    if ($new_email && $new_email !== $user['email']) {
        // Check uniqueness
        $check = $pdo->prepare('SELECT id FROM admin_users WHERE email = ? AND id != ? LIMIT 1');
        $check->execute([$new_email, $user['id']]);
        if ($check->fetchColumn()) { json_out(['error' => 'That email is already in use'], 409); }
        $fields[] = 'email = ?';
        $params[] = $new_email;
    }

    if ($new_password) {
        if (strlen($new_password) < 8) { json_out(['error' => 'New password must be at least 8 characters'], 400); }
        $fields[] = 'password_hash = ?';
        $params[] = password_hash($new_password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    if (empty($fields)) { json_out(['error' => 'Nothing to update'], 400); }

    $params[] = $user['id'];
    $pdo->prepare('UPDATE admin_users SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);

    json_out(['success' => true]);
}

json_out(['error' => 'Unknown action'], 400);
