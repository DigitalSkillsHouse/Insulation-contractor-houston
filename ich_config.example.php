<?php
/**
 * ich_config.php — Server configuration (NOT committed to Git)
 * Copy this file to ich_config.php, fill in real values, upload to public_html root.
 */

// MySQL (Hostinger — connect to 127.0.0.1 from PHP)
define('ICH_DB_HOST', '127.0.0.1');
define('ICH_DB_NAME', 'u457330026_ich_leads');   // exact name Hostinger assigned
define('ICH_DB_USER', 'u457330026_ich_app');       // exact user Hostinger assigned
define('ICH_DB_PASS', 'CHANGE_ME');

// JWT signing key — generate a long random string, keep it secret
define('ICH_JWT_SECRET', 'CHANGE_ME_TO_A_LONG_RANDOM_STRING');

// Token lifetime in seconds (default 8 hours)
define('ICH_TOKEN_TTL', 28800);

// Admin login credentials — only used by setup.php on first run
define('ICH_ADMIN_EMAIL',    'your-email@example.com');
define('ICH_ADMIN_PASSWORD', 'CHANGE_ME');

// One-time setup key — used to protect /api/setup.php
// Set a strong random string here, run setup once, then delete setup.php
define('ICH_SETUP_KEY', 'CHANGE_ME_RANDOM_KEY');
