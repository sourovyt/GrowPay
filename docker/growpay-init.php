<?php
/**
 * GrowPay first-boot initialiser (Render).
 *
 * Why this exists: the stock Profess0rPay web installer only supports
 * port 3306 with no TLS and writes pp-config.php to disk. Render's
 * filesystem is ephemeral and free managed MySQL (TiDB Cloud) needs
 * TLS on port 4000, so instead:
 *
 *   1. pp-config.php is regenerated from DB_* environment variables
 *      on every boot (secrets live only in Render env vars).
 *   2. If the database has no pp_admin table yet, install/database.sql
 *      is imported exactly like the web installer does, the brand is
 *      set to GrowPay with the shipped logo, and the admin account is
 *      created from ADMIN_* environment variables.
 *   3. On later boots with an existing database it never wipes data.
 *      If ADMIN_PASSWORD is set, the admin password is re-synced from
 *      it on every boot (so changing it in Render and redeploying is
 *      the password-reset path), and login-throttle state is cleared
 *      so a locked-out owner can sign in right after a redeploy.
 *
 * Passwords are read from the environment and never printed.
 */

declare(strict_types=1);

$root = getenv('GROWPAY_ROOT') ?: '/var/www/html';

function env(string $key, string $default = ''): string
{
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
}

function log_line(string $msg): void
{
    fwrite(STDOUT, "[growpay] {$msg}\n");
}

$dbHost = env('DB_HOST');
if ($dbHost === '') {
    log_line('DB_HOST not set, skipping config write. The web installer will show; set DB_* env vars for a permanent setup.');
    exit(0);
}

$dbPort = env('DB_PORT', '4000');
$dbName = env('DB_NAME', 'growpay');
$dbUser = env('DB_USER');
$dbPass = env('DB_PASSWORD');
$dbSsl  = in_array(strtolower(env('DB_SSL', 'true')), ['1', 'true', 'yes'], true);
$brand  = env('BRAND_NAME', 'GrowPay');
$siteUrl = rtrim(env('SITE_URL', env('RENDER_EXTERNAL_URL')), '/');
if ($siteUrl !== '') {
    $siteUrl .= '/';
}

// 1. Write pp-config.php from env (same keys the installer writes, + db_ssl)
$config = "<?php\n"
    . '$db_host = ' . var_export($dbHost, true) . ";\n"
    . '$db_port = ' . var_export($dbPort, true) . ";\n"
    . '$db_user = ' . var_export($dbUser, true) . ";\n"
    . '$db_pass = ' . var_export($dbPass, true) . ";\n"
    . '$db_name = ' . var_export($dbName, true) . ";\n"
    . '$db_prefix = ' . var_export('pp_', true) . ";\n"
    . '$db_ssl = ' . var_export($dbSsl, true) . ";\n";
if (file_put_contents($root . '/pp-config.php', $config, LOCK_EX) === false) {
    fwrite(STDERR, "[growpay] ERROR: could not write pp-config.php\n");
    exit(1);
}
// Apache runs as www-data while this init runs as root. A root-owned
// 0640 config is unreadable by Apache, and require() then fatals with a
// blank page. Hand the file to www-data, keeping 0640.
if (!@chown($root . '/pp-config.php', 'www-data')) {
    @chmod($root . '/pp-config.php', 0644);
} else {
    @chmod($root . '/pp-config.php', 0640);
}
log_line('pp-config.php written from environment variables.');

// 2. Connect (retry: free DB / Render cold start can be slow to wake)
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
if ($dbSsl) {
    $ca = '/etc/ssl/certs/ca-certificates.crt';
    if (is_file($ca)) {
        $options[PDO::MYSQL_ATTR_SSL_CA] = $ca;
    }
    $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
}

$pdo = null;
$lastError = '';
for ($attempt = 1; $attempt <= 12; $attempt++) {
    try {
        $pdo = new PDO(
            "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
            $dbUser,
            $dbPass,
            $options
        );
        break;
    } catch (PDOException $e) {
        $lastError = $e->getMessage();
        log_line("database not reachable yet (attempt {$attempt}/12), retrying in 5s...");
        sleep(5);
    }
}
if ($pdo === null) {
    fwrite(STDERR, "[growpay] ERROR: database connection failed: {$lastError}\n");
    exit(1);
}
log_line('database connected.');

function tableExists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function createAdmin(PDO $pdo): void
{
    $name  = env('ADMIN_NAME', 'Sourov');
    $email = env('ADMIN_EMAIL');
    $pass  = env('ADMIN_PASSWORD');
    if ($email === '' || $pass === '') {
        log_line('WARNING: ADMIN_EMAIL / ADMIN_PASSWORD not set, no admin account created. Set them in Render env vars and redeploy.');
        return;
    }
    $stmt = $pdo->prepare(
        "INSERT INTO pp_admin (a_id, full_name, username, email, password, status, role, created_date, updated_date)
         VALUES (?, ?, 'admin', ?, ?, 'active', 'admin', NOW(), NOW())"
    );
    $stmt->execute(['0242809184', $name, $email, password_hash($pass, PASSWORD_BCRYPT)]);
    log_line("admin account created for {$email}. You can now delete ADMIN_PASSWORD from Render env vars.");
}

// 3. First boot only: import schema like install/index.php does
if (!tableExists($pdo, 'pp_admin')) {
    $sqlFile = $root . '/install/database.sql';
    if (!is_file($sqlFile)) {
        fwrite(STDERR, "[growpay] ERROR: install/database.sql missing, cannot initialise database.\n");
        exit(1);
    }
    log_line('empty database detected, importing install/database.sql ...');
    $pdo->exec("SET SESSION sql_mode = ''");
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

    $sql = (string) file_get_contents($sqlFile);
    $sql = preg_replace('/^--.*$/m', '', $sql);
    $sql = preg_replace('/^\/\*(?!!).*?\*\/$/sm', '', $sql);
    foreach (explode(';', $sql) as $query) {
        $query = trim($query);
        if ($query !== '') {
            $pdo->exec($query);
        }
    }

    $tablesToClean = ['pp_login_session_meta', 'pp_browser_log', 'pp_customer', 'pp_transaction',
        'pp_sms_data', 'pp_api', 'pp_invoice', 'pp_invoice_items', 'pp_payment_link',
        'pp_payment_link_field', 'pp_device', 'pp_webhook_log', 'pp_gateways',
        'pp_gateways_parameter', 'pp_domain', 'pp_faq', 'pp_currency', 'pp_notifications',
        'pp_system_logs', 'pp_admin_audit', 'pp_balance_verification'];
    foreach ($tablesToClean as $table) {
        if (tableExists($pdo, $table)) {
            $pdo->exec("TRUNCATE TABLE `{$table}`");
        }
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

    $currencies = [
        ['BDT', '৳', 1.0], ['USD', '$', 125.0], ['USDT', '₮', 138.0],
        ['EUR', '€', 135.0], ['GBP', '£', 158.0], ['INR', '₹', 1.45], ['AED', 'د.إ', 34.0],
    ];
    $cur = $pdo->prepare(
        "INSERT INTO pp_currency (brand_id, code, symbol, rate, created_date, updated_date)
         VALUES ('9675068878', ?, ?, ?, NOW(), NOW())"
    );
    foreach ($currencies as $c) {
        $cur->execute($c);
    }

    // Brand: GrowPay + shipped logo (in the repo, so it survives restarts)
    $logo = $siteUrl !== '' ? $siteUrl . 'assets/images/growpay-logo.png' : 'assets/images/growpay-logo.png';
    $stmt = $pdo->prepare(
        "UPDATE pp_brands SET name = ?, autoExchange = 'disabled', favicon = ?, logo = ?,
         redirect_url = '', support_email_address = '--', support_phone_number = '--',
         support_website = '--', whatsapp_number = '--', telegram = '--',
         facebook_messenger = '--', facebook_page = '--'"
    );
    $stmt->execute([$brand, $logo, $logo]);

    $pdo->exec("UPDATE pp_env SET value = '--' WHERE option_name IN ('last-auto-update-check', 'last-update-version-name', 'last-update-version')");
    $ver = $pdo->prepare("SELECT COUNT(*) FROM pp_env WHERE option_name = 'pp_version'");
    $ver->execute();
    if ((int) $ver->fetchColumn() > 0) {
        $pdo->exec("UPDATE pp_env SET value = '2.0.3' WHERE option_name = 'pp_version'");
    } else {
        $pdo->exec("INSERT INTO pp_env (brand_id, option_name, value) VALUES ('0', 'pp_version', '2.0.3')");
    }

    $pdo->exec('DELETE FROM pp_admin');
    createAdmin($pdo);
    log_line("database initialised, brand set to {$brand}.");
} else {
    $count = (int) $pdo->query('SELECT COUNT(*) FROM pp_admin')->fetchColumn();
    if ($count === 0) {
        createAdmin($pdo);
    } else {
        log_line('existing database found, nothing to initialise.');
    }
}

// 4. Every boot: re-sync admin password from ADMIN_PASSWORD (if set) and
// clear login-throttle state. This is the owner's password-reset path:
// change ADMIN_PASSWORD in Render, redeploy, sign in with the new value.
// Delete ADMIN_PASSWORD from Render env afterwards if the password should
// stop being re-synced on each redeploy.
$adminPass = env('ADMIN_PASSWORD');
if ($adminPass !== '' && tableExists($pdo, 'pp_admin')) {
    $adminEmail = env('ADMIN_EMAIL');
    $hash = password_hash($adminPass, PASSWORD_BCRYPT);
    $updated = 0;
    if ($adminEmail !== '') {
        $stmt = $pdo->prepare(
            "UPDATE pp_admin SET password = ?, status = 'active', updated_date = NOW() WHERE email = ?"
        );
        $stmt->execute([$hash, $adminEmail]);
        $updated = $stmt->rowCount();
    }
    if ($updated === 0) {
        // No row matched the env email (or none was set): fall back to the
        // single admin-role account if there is exactly one, so the owner
        // is never locked out by an email typo in the env vars.
        $ids = $pdo->query("SELECT id FROM pp_admin WHERE role = 'admin'")->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) === 1) {
            $stmt = $pdo->prepare(
                "UPDATE pp_admin SET password = ?, status = 'active', updated_date = NOW() WHERE id = ?"
            );
            $stmt->execute([$hash, $ids[0]]);
            $updated = $stmt->rowCount();
        }
    }
    if ($updated > 0) {
        log_line('admin password synced from environment.');
    } else {
        log_line('WARNING: ADMIN_PASSWORD set but no matching admin account found to sync.');
    }
}

// pp_auth_state holds both login-throttle counters (secret_hash IS NULL,
// written by ppAuthThrottle) and temporary-login/reset tokens
// (secret_hash NOT NULL, written by ppIssueTemporaryLogin). Clear only
// the throttle rows so a redeploy un-locks sign-in without killing any
// pending reset token.
if (tableExists($pdo, 'pp_auth_state')) {
    $cleared = $pdo->exec('DELETE FROM pp_auth_state WHERE secret_hash IS NULL');
    log_line("login throttle state cleared ({$cleared} row(s) removed from pp_auth_state).");
}

log_line('init done.');
