<?php
/**
 * setup.php — One-time DB initialization
 * Run once: https://insulationcontractorhouston.com/api/setup?setup_key=YOUR_SETUP_KEY
 * DELETE THIS FILE after first run.
 */

header('Content-Type: text/html; charset=utf-8');

require_once __DIR__ . '/../ich_config.php';

// Guard with the setup key defined in ich_config.php
$provided = trim((string)($_GET['setup_key'] ?? ''));
if (!defined('ICH_SETUP_KEY') || $provided !== ICH_SETUP_KEY || $provided === '') {
    http_response_code(403);
    echo '<h2>403 Forbidden</h2><p>Missing or wrong setup_key.</p>';
    exit;
}

function out(string $msg, bool $ok = true): void {
    echo '<p style="color:' . ($ok ? '#1a7a1a' : '#a00') . '">' . htmlspecialchars($msg) . '</p>';
    flush();
}

echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Setup</title></head><body>';
echo '<h2>ICH — Database Setup</h2>';

try {
    $pdo = new PDO(
        'mysql:host=' . ICH_DB_HOST . ';dbname=' . ICH_DB_NAME . ';charset=utf8mb4',
        ICH_DB_USER,
        ICH_DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    out('Connected to MySQL.');

    // ── leads ──────────────────────────────────────────────────────────────────
    $pdo->exec("CREATE TABLE IF NOT EXISTS leads (
        id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        lead_id        VARCHAR(20)   NOT NULL UNIQUE,
        name           VARCHAR(255)  NOT NULL DEFAULT '',
        phone          VARCHAR(50)   NOT NULL DEFAULT '',
        email          VARCHAR(255)  NOT NULL DEFAULT '',
        zip            VARCHAR(20)   NOT NULL DEFAULT '',
        city           VARCHAR(100)  NOT NULL DEFAULT '',
        service        VARCHAR(100)  NOT NULL DEFAULT '',
        type           VARCHAR(50)   NOT NULL DEFAULT 'Form Submission',
        status         VARCHAR(30)   NOT NULL DEFAULT 'new',
        notes          TEXT,
        page_url       VARCHAR(2000) NOT NULL DEFAULT '',
        location_data  TEXT,
        value          DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        submitted_at   DATETIME      NOT NULL,
        created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_status (status),
        INDEX idx_submitted (submitted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    out('Table `leads` ready.');

    // ── admin_users ────────────────────────────────────────────────────────────
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_users (
        id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        email         VARCHAR(255) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        role          VARCHAR(30)  NOT NULL DEFAULT 'admin',
        is_active     TINYINT(1)   NOT NULL DEFAULT 1,
        created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    out('Table `admin_users` ready.');

    // ── site_settings ──────────────────────────────────────────────────────────
    $pdo->exec("CREATE TABLE IF NOT EXISTS site_settings (
        setting_key   VARCHAR(100) NOT NULL PRIMARY KEY,
        setting_value TEXT,
        updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    out('Table `site_settings` ready.');

    // ── Default settings ───────────────────────────────────────────────────────
    $defaults = [
        'phone'   => '(832) 291-2738',
        'email'   => 'info@insulationcontractorhouston.com',
        'address' => 'Central Park Vista Ln, Houston, TX 77080',
        'hours'   => 'Mon–Sat 8am–6pm',
    ];
    $ins = $pdo->prepare(
        'INSERT IGNORE INTO site_settings (setting_key, setting_value) VALUES (?, ?)'
    );
    foreach ($defaults as $k => $v) { $ins->execute([$k, $v]); }
    out('Default site settings inserted.');

    // ── Admin user ─────────────────────────────────────────────────────────────
    if (!defined('ICH_ADMIN_EMAIL') || !defined('ICH_ADMIN_PASSWORD')) {
        out('ICH_ADMIN_EMAIL / ICH_ADMIN_PASSWORD not defined in ich_config.php — skipping admin user.', false);
    } else {
        $check = $pdo->prepare('SELECT id FROM admin_users WHERE email = ? LIMIT 1');
        $check->execute([ICH_ADMIN_EMAIL]);
        if ($check->fetchColumn()) {
            out('Admin user ' . ICH_ADMIN_EMAIL . ' already exists — skipped.');
        } else {
            $hash = password_hash(ICH_ADMIN_PASSWORD, PASSWORD_BCRYPT, ['cost' => 12]);
            $pdo->prepare('INSERT INTO admin_users (email, password_hash) VALUES (?, ?)')->execute([ICH_ADMIN_EMAIL, $hash]);
            out('Admin user created: ' . ICH_ADMIN_EMAIL);
        }
    }

    echo '<hr><p><strong>Setup complete!</strong> Delete or rename this file now.</p>';

} catch (PDOException $e) {
    out('DB error: ' . $e->getMessage(), false);
}

echo '</body></html>';
