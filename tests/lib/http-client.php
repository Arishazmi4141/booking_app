<?php
/**
 * Shared helpers for the HTTP test scripts (CLI only): check() counter, Browser (cookie jar, CSRF, multipart), redirects_to().
 * The including script must define BASE (admin or site URL with trailing slash) first.
 */

$passed = 0;
$failed = 0;
function check($label, $condition, $extra = '')
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label" . ($extra !== '' ? "  [$extra]" : '') . "\n";
    }
}

/** Minimal browser: cookie jar, no automatic redirects. */
class Browser
{
    private $jar;
    public $last = ['status' => 0, 'location' => '', 'body' => ''];

    public function __construct()
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'adm');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    public function request($method, $url, array $data = [], array $headers = [])
    {
        $url = preg_match('#^https?://#', $url) ? $url : (str_starts_with($url, '/') ? 'http://localhost:8080' . $url : BASE . $url);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 20,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            $hasFile = (bool) array_filter($data, fn($v) => $v instanceof CURLFile);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $hasFile ? $data : http_build_query($data));   // files → multipart
        }
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $head = substr((string) $raw, 0, $headerSize);
        preg_match('/^Location:\s*(.+)$/mi', $head, $m);
        $this->last = ['status' => $status, 'location' => trim($m[1] ?? ''), 'body' => substr((string) $raw, $headerSize), 'headers' => $head];
        return $this->last;
    }

    public function get($url) { return $this->request('GET', $url); }

    /**
     * A prepared POST curl handle (this browser's cookies, CSRF token from the last page) that is NOT run yet —
     * for firing several requests at the same moment with curl_multi (concurrency tests). Headers are not returned.
     */
    public function post_handle($url, array $data, array $headers = [])
    {
        $data += ['csrf_token' => $this->token()];
        $ch = curl_init(preg_match('#^https?://#', $url) ? $url : BASE . $url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30,
            CURLOPT_COOKIEFILE => $this->jar, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_HTTPHEADER => $headers,
        ]);
        return $ch;
    }

    /** POST with the CSRF token taken from the given page (or the last page). */
    public function post($url, array $data, $tokenFrom = null)
    {
        if ($tokenFrom !== null) {
            $this->get($tokenFrom);
        }
        if (!array_key_exists('csrf_token', $data)) {
            $data['csrf_token'] = $this->token();
        }
        return $this->request('POST', $url, $data);
    }

    public function token()
    {
        preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $this->last['body'], $m);
        return $m[1] ?? '';
    }

    /** Value of a cookie from the jar (Netscape format: domain, flag, path, secure, expiry, name, value). */
    public function cookie($name)
    {
        foreach (file($this->jar) as $line) {
            $parts = explode("\t", trim($line));
            if (count($parts) === 7 && $parts[5] === $name) {
                return $parts[6];
            }
        }
        return '';
    }

    /** Follow one redirect and return the page. */
    public function follow()
    {
        return $this->get($this->last['location']);
    }

    public function login($email, $password)
    {
        $this->get('index.php');
        return $this->post('index.php', ['email' => $email, 'password' => $password]);
    }
}

function redirects_to($res, $file)
{
    return in_array($res['status'], [301, 302, 303], true) && str_contains($res['location'], $file);
}

/** is_file() without PHP's stat cache (the cache would report a deleted file as still present). */
function file_now($path)
{
    clearstatcache();
    return is_file($path);
}

/** Size of logs/php-error.log now — pass it to php_errors_since() at the end of a test run. */
function log_mark()
{
    clearstatcache();
    $file = LOG_PATH . '/php-error.log';
    return is_file($file) ? filesize($file) : 0;
}

/** PHP warnings/notices/errors written to logs/php-error.log since log_mark() (SQL errors are logged separately). */
function php_errors_since($mark)
{
    clearstatcache();
    $file = LOG_PATH . '/php-error.log';
    $new = is_file($file) ? (string) file_get_contents($file, false, null, $mark) : '';
    preg_match_all('/^.*PHP (Warning|Notice|Fatal error|Deprecated|Parse error).*$/m', $new, $m);
    return $m[0];
}
