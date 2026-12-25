<?php
/**
 * SAMPLE config — copy this file to config/config.php on the server and fill in the real
 * database password (and APP_ORIGIN / APP_ENV). The real config/config.php is NOT in git
 * (it holds the live password). See docs/DEPLOYMENT.md.
 */
define('APP_ENV', 'production');           

// Live server (cPanel). DB_HOST stays 'localhost': MySQL runs on the same server as the site.
define('DB_HOST', 'localhost');
define('DB_NAME', 'gsapatna_booking_app');
define('DB_USER', 'gsapatna_booking_app');
define('DB_PASS', '');            // <-- apne server ka DB password yahan daalein


// define('DB_HOST', 'localhost');
// define('DB_NAME', 'booking_app');
// define('DB_USER', 'root');
// define('DB_PASS', '');

define('BASE_URL', '/booking_app');        

define('APP_ORIGIN', 'https://gsaservices.in');   
define('ADMIN_DIR', 'booking@1937admin');


define('LICENSE_DOMAINS', ['gsaservices.in', 'www.gsaservices.in', 'localhost', '127.0.0.1']);

define('APP_TIMEZONE', 'Asia/Kolkata');
define('DB_TIMEZONE', '+05:30');          


define('ROOT_PATH', dirname(__DIR__));
define('UPLOAD_PATH', ROOT_PATH . '/uploads');
define('LOG_PATH', ROOT_PATH . '/logs');
define('ADMIN_PATH', ROOT_PATH . '/' . ADMIN_DIR);


error_reporting(E_ALL);
ini_set('display_errors', APP_ENV === 'development' ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', LOG_PATH . '/php-error.log');
date_default_timezone_set(APP_TIMEZONE);


if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('BKSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => BASE_URL . '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}


class dbClass
{
    public $conn;
    private $error;

    public function __construct()
    {
        $this->connect();
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    private function connect()
    {
        try {
            $this->conn = new PDO(
                'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    // Timezone + strict mode (invalid/too-long data is rejected instead of silently changed)
                    PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '" . DB_TIMEZONE . "', sql_mode = "
                        . "'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'",
                ]
            );
        } catch (PDOException $e) {
            $this->error = 'Database connection failed: ' . $e->getMessage();
            error_log($this->error);
            $this->conn = null;
        }
        return $this->conn;
    }

    public function isConnected()
    {
        return $this->conn instanceof PDO;
    }

    public function disconnect()
    {
        $this->conn = null;
    }

    // ----- Transactions -----------------------------------------------------
    public function startTransaction()
    {
        return $this->conn ? $this->conn->beginTransaction() : false;
    }

    public function commitTransaction()
    {
        return $this->conn ? $this->conn->commit() : false;
    }

    public function rollbackTransaction()
    {
        return ($this->conn && $this->conn->inTransaction()) ? $this->conn->rollBack() : false;
    }

    // ----- Queries ----------------------------------------------------------
    /** Runs a prepared statement. Returns the PDOStatement, or false on error (error is logged). */
    private function run($query, $params = [])
    {
        if (!$this->conn) {
            $this->error = 'No database connection';
            return false;
        }
        try {
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            return $stmt;
        } catch (PDOException $e) {
            $this->error = 'SQL error: ' . $e->getMessage();
            error_log($this->error . ' | Query: ' . $query);
            return false;
        }
    }

    /** One row (assoc array), or false if no row / error. */
    public function getData($query, $params = [])
    {
        $stmt = $this->run($query, $params);
        return $stmt ? $stmt->fetch() : false;
    }

    /** All rows (array of assoc arrays), or false on error. */
    public function getAllData($query, $params = [])
    {
        $stmt = $this->run($query, $params);
        return $stmt ? $stmt->fetchAll() : false;
    }

    /** Number of rows affected/returned by the statement, or false on error. */
    public function getRowCount($query, $params = [])
    {
        $stmt = $this->run($query, $params);
        return $stmt ? $stmt->rowCount() : false;
    }

    /** First column of the first row as int — use for COUNT(*) queries. */
    public function getProductCount($query, $params = [])
    {
        $stmt = $this->run($query, $params);
        if (!$stmt) {
            return false;
        }
        $count = $stmt->fetchColumn();
        return $count !== false ? (int) $count : 0;
    }

    /** First column of the first row as-is (e.g. SUM(), a single value). Null if no row. */
    public function getValue($query, $params = [])
    {
        $stmt = $this->run($query, $params);
        if (!$stmt) {
            return false;
        }
        $value = $stmt->fetchColumn();
        return $value === false ? null : $value;
    }

    /** Raw SQL without parameters (schema changes only — never with user input). */
    public function execute($query)
    {
        if (!$this->conn) {
            return false;
        }
        try {
            return $this->conn->exec($query) !== false;
        } catch (PDOException $e) {
            $this->error = 'SQL error: ' . $e->getMessage();
            error_log($this->error);
            return false;
        }
    }

    /** INSERT — returns the new id, or false on error. */
    public function insertData($query, $params = [])
    {
        $stmt = $this->run($query, $params);
        return $stmt ? $this->conn->lastInsertId() : false;
    }

    /** Any write statement — returns true/false. */
    public function executeStatement($query, $params = [])
    {
        return $this->run($query, $params) !== false;
    }

    /** UPDATE — returns true/false. */
    public function updateData($query, $params = [])
    {
        return $this->run($query, $params) !== false;
    }

    public function getDataWithParams($query, $params = [])
    {
        return $this->getData($query, $params);
    }

    public function lastInsertId()
    {
        return $this->conn ? $this->conn->lastInsertId() : false;
    }

    public function getError()
    {
        return $this->error;
    }

    // ----- String utilities (kept from the original class) -----------------
    /** NOT for SQL safety — prepared statements already handle that. */
    public function addStr($val)
    {
        if (is_array($val)) {
            foreach ($val as &$element) {
                $element = $this->addStr($element);
            }
            return $val;
        }
        return addslashes(trim((string) $val));
    }

    public function removeStr($val)
    {
        return stripslashes(trim((string) $val));
    }

    public function slug($string)
    {
        $string = preg_replace('/[^a-zA-Z0-9\s-]/', '', (string) $string);
        return strtolower(trim(preg_replace('/[\s-]+/', '-', $string), '-'));
    }

    public function slugToSentence($slug)
    {
        if (!$slug) {
            return null;
        }
        return implode(' ', array_map('ucfirst', explode('-', $slug)));
    }

    /** Trimmed POST value as a raw string (escape on output with e()). */
    public function sanitize($key, $filter = FILTER_UNSAFE_RAW)
    {
        $value = filter_input(INPUT_POST, $key, $filter);
        return is_string($value) ? trim($value) : $value;
    }
}

// ---------------------------------------------------------------------------
// 6. Connect + load shared functions
// ---------------------------------------------------------------------------
$db = new dbClass();

require_once ROOT_PATH . '/functions/helpers.php';
require_once ROOT_PATH . '/functions/security.php';
require_once ROOT_PATH . '/functions/auth.php';
require_once ROOT_PATH . '/functions/upload.php';
require_once ROOT_PATH . '/functions/mail.php';
require_once ROOT_PATH . '/functions/notify.php';
require_once ROOT_PATH . '/functions/providers.php';
require_once ROOT_PATH . '/functions/addresses.php';
require_once ROOT_PATH . '/functions/booking.php';
require_once ROOT_PATH . '/functions/payments.php';
require_once ROOT_PATH . '/functions/browse.php';
require_once ROOT_PATH . '/functions/content.php';
require_once ROOT_PATH . '/functions/license.php';

if (!$db->isConnected()) {
    $msg = APP_ENV === 'development' ? $db->getError() : 'Service temporarily unavailable. Please try again later.';
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $msg . PHP_EOL);
        exit(1);
    }
    if (is_ajax()) {
        json_response(false, 'Service temporarily unavailable.', [], 503);
    }
    http_response_code(503);
    exit('<h1>Service unavailable</h1><p>' . e($msg) . '</p>');
}

if (PHP_SAPI !== 'cli') {
    send_security_headers();
    license_check();               // domain lock (functions/license.php, CLAUDE.md §15) — wrong domain stops here
    validate_customer_session();   // blocked account / password changed elsewhere → logged out now
    // Maintenance mode (admin setting): the public site shows a notice; the admin panel keeps working,
    // and logged-in admins can still preview the site.
    $inAdminArea = str_starts_with($_SERVER['SCRIPT_NAME'] ?? '', BASE_URL . '/' . ADMIN_DIR . '/');
    if (!$inAdminArea && empty($_SESSION['admin']['id']) && setting('maintenance_mode', '0') === '1') {
        http_response_code(503);
        header('Retry-After: 3600');
        if (is_ajax()) {
            json_response(false, 'The site is under maintenance. Please try again shortly.', [], 503);
        }
        exit('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Under maintenance</title><link rel="stylesheet" href="' . e(asset('css/style.css')) . '"></head>'
            . '<body><main class="auth-wrap"><div class="text-center container-narrow"><h1>We&rsquo;ll be right back</h1>'
            . '<p class="text-muted">' . e(setting('site_name', 'Booking App')) . ' is undergoing scheduled maintenance. Please check back soon.</p>'
            . '</div></main></body></html>');
    }
}
