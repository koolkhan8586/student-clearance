<?php
// Keep users logged in for 24 hours of inactivity instead of the PHP
// defaults (a browser-session-only cookie, and a ~24 minute server-side
// session.gc_maxlifetime) — both of which were logging people out far
// sooner than the cookie's own lifetime implied.
$sessionLifetimeSeconds = 24 * 60 * 60;
ini_set('session.gc_maxlifetime', (string) $sessionLifetimeSeconds);
session_cache_limiter('');
session_set_cookie_params([
    'lifetime' => $sessionLifetimeSeconds,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type");
header("Content-Type: application/json");
header("Cache-Control: no-store, no-cache, must-revalidate");
header("Pragma: no-cache");

const REMEMBER_COOKIE_NAME = 'remember_token';
const REMEMBER_TOKEN_LIFETIME = 24 * 60 * 60;

function setRememberCookie($rawToken, $expiresAt) {
    setcookie(REMEMBER_COOKIE_NAME, $rawToken, [
        'expires'  => $expiresAt,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
}

function clearRememberCookie() {
    setcookie(REMEMBER_COOKIE_NAME, '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
}

// Not logged in via the current PHP session? Fall back to the long-lived
// remember-me cookie (backed by auth_tokens, not PHP's own session storage)
// before giving up — see the auth_tokens table comment for why this exists.
function requireAuth() {
    if (empty($_SESSION['user'])) {
        global $pdo;
        if (!empty($pdo) && !empty($_COOKIE[REMEMBER_COOKIE_NAME])) {
            try {
                $tokenHash = hash('sha256', $_COOKIE[REMEMBER_COOKIE_NAME]);
                $stmt = $pdo->prepare("SELECT u.id, u.username, u.role, u.permissions
                    FROM auth_tokens t JOIN users u ON u.id = t.user_id
                    WHERE t.token_hash = ? AND t.expires_at > NOW()");
                $stmt->execute([$tokenHash]);
                $row = $stmt->fetch();
                if ($row) {
                    $_SESSION['user'] = [
                        'id'          => $row['id'],
                        'username'    => $row['username'],
                        'role'        => $row['role'],
                        'permissions' => json_decode($row['permissions'] ?? '[]'),
                    ];
                    $newExpiresAt = time() + REMEMBER_TOKEN_LIFETIME;
                    $upd = $pdo->prepare("UPDATE auth_tokens SET expires_at = ? WHERE token_hash = ?");
                    $upd->execute([date('Y-m-d H:i:s', $newExpiresAt), $tokenHash]);
                    setRememberCookie($_COOKIE[REMEMBER_COOKIE_NAME], $newExpiresAt);
                    return;
                }
            } catch (\Exception $e) {
                // Fall through to the 401 below.
            }
        }
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Not authenticated']);
        exit;
    }
}

const DEFAULT_MESSAGE_TEMPLATE = "Dear {name},\n\nYour Fee Clearance Report is ready.\n\nRegistration No: {reg_no}\nDegree Program: {degree}\nBatch/Session: {batch}\n\nTotal Scholarship: {scholarship}\nNet Payable: {net_payable}\n\nRegards,\n{from_name}";

function requireAdmin() {
    requireAuth();
    if (($_SESSION['user']['role'] ?? '') !== 'admin') {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Admin access required']);
        exit;
    }
}

// --- Minimal SMTP client (no external dependencies) ---
// Builds a multipart/mixed body (text + one attachment) when $attachment is given
// (['filename' => ..., 'mimeType' => ..., 'content' => raw bytes]), otherwise just
// returns the plain text body unchanged. Returns [boundary-or-null, body-string].
function buildMimeBody($textBody, $attachment) {
    if (!$attachment) return [null, $textBody];
    $boundary = 'b' . md5(uniqid('', true));
    $mime = "--$boundary\r\n";
    $mime .= "Content-Type: text/plain; charset=UTF-8\r\n\r\n";
    $mime .= $textBody . "\r\n\r\n";
    $mime .= "--$boundary\r\n";
    $mime .= "Content-Type: {$attachment['mimeType']}; name=\"{$attachment['filename']}\"\r\n";
    $mime .= "Content-Transfer-Encoding: base64\r\n";
    $mime .= "Content-Disposition: attachment; filename=\"{$attachment['filename']}\"\r\n\r\n";
    $mime .= chunk_split(base64_encode($attachment['content']));
    $mime .= "--$boundary--";
    return [$boundary, $mime];
}

// --- Decode a browser file upload sent as a data: URL (e.g. from FileReader's
// readAsDataURL()) into [mimeType, base64 payload]. Used for storing small
// proof-of-discount attachments directly in the database — kept as base64
// text (not re-decoded) so it round-trips to the frontend without another
// encode/decode pass. ---
function parseDataUrlUpload($dataUrl, $allowedTypes, $maxBytes) {
    if (!preg_match('/^data:([^;]+);base64,(.+)$/s', (string) $dataUrl, $m)) {
        throw new Exception("Attachment must be a valid file upload");
    }
    $mimeType = $m[1];
    $base64 = $m[2];
    if (!in_array($mimeType, $allowedTypes, true)) {
        throw new Exception("Attachment must be one of: " . implode(', ', $allowedTypes));
    }
    $decoded = base64_decode($base64, true);
    if ($decoded === false) throw new Exception("Attachment could not be decoded");
    if (strlen($decoded) > $maxBytes) {
        throw new Exception("Attachment is too large (max " . round($maxBytes / 1024 / 1024, 1) . "MB)");
    }
    return [$mimeType, $base64];
}

function sendSmtpMail($host, $port, $username, $password, $fromEmail, $fromName, $toEmail, $subject, $body, $attachment = null) {
    $secure = ($port == 465) ? 'ssl://' : '';
    $sock = @fsockopen($secure . $host, $port, $errno, $errstr, 15);
    if (!$sock) {
        throw new Exception(
            "Could not connect to $host:$port ($errstr). This server could not reach the SMTP host at all — " .
            "usually the hosting provider blocks outbound mail ports (25/465/587), the host/port in Settings is " .
            "wrong, or the mail server only accepts connections from specific IPs. Check the host/port first, " .
            "then ask your hosting provider whether outbound SMTP is allowed and try the other common port " .
            "(465 for implicit TLS, 587 for STARTTLS)."
        );
    }
    stream_set_timeout($sock, 15);

    $expect = function ($sock, $codes) {
        $response = '';
        while ($line = fgets($sock, 515)) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, (array) $codes)) {
            throw new Exception("SMTP error: " . trim($response));
        }
        return $response;
    };

    $send = function ($sock, $cmd) { fwrite($sock, $cmd . "\r\n"); };

    $expect($sock, 220);
    $send($sock, "EHLO " . ($_SERVER['SERVER_NAME'] ?? 'localhost'));
    $expect($sock, 250);

    if ($port == 587) {
        $send($sock, "STARTTLS");
        $expect($sock, 220);
        if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new Exception("Failed to enable TLS");
        }
        $send($sock, "EHLO " . ($_SERVER['SERVER_NAME'] ?? 'localhost'));
        $expect($sock, 250);
    }

    $send($sock, "AUTH LOGIN");
    $expect($sock, 334);
    $send($sock, base64_encode($username));
    $expect($sock, 334);
    $send($sock, base64_encode($password));
    $expect($sock, 235);

    $send($sock, "MAIL FROM:<$fromEmail>");
    $expect($sock, 250);
    $send($sock, "RCPT TO:<$toEmail>");
    $expect($sock, [250, 251]);
    $send($sock, "DATA");
    $expect($sock, 354);

    list($boundary, $mimeBody) = buildMimeBody($body, $attachment);

    $headers = "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <$fromEmail>\r\n";
    $headers .= "To: <$toEmail>\r\n";
    $headers .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= $boundary
        ? "Content-Type: multipart/mixed; boundary=\"$boundary\"\r\n"
        : "Content-Type: text/plain; charset=UTF-8\r\n";
    $headers .= "Date: " . date('r') . "\r\n";

    $escapedBody = preg_replace('/^\./m', '..', $mimeBody);
    $send($sock, $headers . "\r\n" . $escapedBody . "\r\n.");
    $expect($sock, 250);

    $send($sock, "QUIT");
    fclose($sock);
    return true;
}

// --- Fallback: PHP's built-in mail() function, used when a raw SMTP socket
// connection can't be established (many hosts block outbound SMTP ports for
// customer scripts but still relay mail() through their own local MTA). ---
function sendPhpMail($fromEmail, $fromName, $toEmail, $subject, $body, $attachment = null) {
    list($boundary, $mimeBody) = buildMimeBody($body, $attachment);

    $headers = "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <$fromEmail>\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= $boundary
        ? "Content-Type: multipart/mixed; boundary=\"$boundary\"\r\n"
        : "Content-Type: text/plain; charset=UTF-8\r\n";
    $encodedSubject = "=?UTF-8?B?" . base64_encode($subject) . "?=";

    // Reset the last-error tracker first — otherwise a stale warning from an earlier
    // suppressed call (e.g. the SMTP attempt's @fsockopen) leaks into this message,
    // since error_get_last() is global and not scoped to this call.
    error_clear_last();
    $ok = @mail($toEmail, $encodedSubject, $mimeBody, $headers, "-f$fromEmail");
    if (!$ok) {
        $err = error_get_last();
        throw new Exception("PHP mail() also failed" . (!empty($err['message']) ? ": " . $err['message'] : " (mail() returned false with no error detail — this usually means no local mail transfer agent/sendmail is configured on this server)"));
    }
    return true;
}

// --- Shared HTTP POST helper (curl if available, stream-context fallback otherwise) ---
// Returns [httpCode, responseBody]. Throws on a connection-level failure (no response
// at all) — an HTTP error status is returned normally so callers can read the body.
function httpPostJson($url, $headers, $payloadJson, $serviceName) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payloadJson,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr) throw new Exception("$serviceName connection failed: $curlErr");
        return [$httpCode, $response];
    }

    // Fall back to a stream-context HTTP request if the curl extension isn't available
    if (!ini_get('allow_url_fopen')) {
        throw new Exception("Neither the PHP curl extension nor allow_url_fopen is enabled on this server. Ask your host to enable one of them.");
    }
    $context = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => implode("\r\n", $headers),
            'content'       => $payloadJson,
            'timeout'       => 20,
            'ignore_errors' => true,
        ],
    ]);
    $response = @file_get_contents($url, false, $context);
    if ($response === false) {
        $err = error_get_last();
        $portHint = '';
        $urlPort = parse_url($url, PHP_URL_PORT);
        if ($urlPort && !in_array((int) $urlPort, [80, 443], true)) {
            $portHint = " This server is also using port $urlPort, a non-standard port that many hosting " .
                "providers block for outbound connections (the same way they often block outbound SMTP " .
                "ports) — if the host is otherwise reachable on 80/443, try putting $serviceName behind a " .
                "reverse proxy on port 443 instead.";
        }
        throw new Exception(
            "$serviceName connection failed: " . ($err['message'] ?? 'unknown error') . ". " .
            "This server doesn't have the PHP curl extension, so it fell back to a plainer HTTP client that " .
            "gives fewer details than curl would (e.g. it can't distinguish a blocked port from a TLS/SSL " .
            "certificate problem) — ask your host to enable curl for clearer diagnostics." . $portHint
        );
    }
    $httpCode = 200;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $httpCode = (int) $m[1];
    }
    return [$httpCode, $response];
}

// --- Minimal WAHA (WhatsApp HTTP API) client ---
function sendWahaText($baseUrl, $session, $apiKey, $chatId, $text) {
    $url = rtrim($baseUrl, '/') . '/api/sendText';
    $payload = json_encode([
        'session' => $session ?: 'default',
        'chatId'  => $chatId,
        'text'    => $text,
    ]);

    $headers = ['Content-Type: application/json'];
    if (!empty($apiKey)) $headers[] = 'X-Api-Key: ' . $apiKey;

    list($httpCode, $response) = httpPostJson($url, $headers, $payload, 'WAHA');
    if ($httpCode < 200 || $httpCode >= 300) throw new Exception("WAHA error ($httpCode): $response");
    return true;
}

// --- Brevo (transactional email API) client — sends over HTTPS, so it isn't
// affected by a host blocking raw outbound SMTP ports. ---
function sendBrevoEmail($apiKey, $fromEmail, $fromName, $toEmail, $subject, $body, $attachment = null) {
    $payload = [
        'sender'      => ['name' => $fromName, 'email' => $fromEmail],
        'to'          => [['email' => $toEmail]],
        'subject'     => $subject,
        'textContent' => $body,
    ];
    if ($attachment) {
        $payload['attachment'] = [[
            'content' => base64_encode($attachment['content']),
            'name'    => $attachment['filename'],
        ]];
    }

    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
        'api-key: ' . $apiKey,
    ];

    list($httpCode, $response) = httpPostJson('https://api.brevo.com/v3/smtp/email', $headers, json_encode($payload), 'Brevo');
    if ($httpCode < 200 || $httpCode >= 300) throw new Exception("Brevo error ($httpCode): $response");
    return true;
}

// --- Gmail API (Google Workspace) client, authenticated as a service account
// with domain-wide delegation. Sends over HTTPS via Google's REST API rather
// than raw SMTP, so it isn't affected by a host blocking outbound SMTP ports. ---
function base64UrlEncode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function getGoogleAccessToken($serviceAccountJson, $delegatedUser) {
    $creds = json_decode($serviceAccountJson, true);
    if (!$creds || empty($creds['client_email']) || empty($creds['private_key'])) {
        throw new Exception("Invalid Google service account JSON — check it was pasted in full and correctly under Settings.");
    }

    $now = time();
    $header = ['alg' => 'RS256', 'typ' => 'JWT'];
    $claims = [
        'iss'   => $creds['client_email'],
        'scope' => 'https://www.googleapis.com/auth/gmail.send',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'exp'   => $now + 3600,
        'iat'   => $now,
        'sub'   => $delegatedUser,
    ];

    $signingInput = base64UrlEncode(json_encode($header)) . '.' . base64UrlEncode(json_encode($claims));
    $signature = '';
    $signed = openssl_sign($signingInput, $signature, $creds['private_key'], 'sha256WithRSAEncryption');
    if (!$signed) throw new Exception("Failed to sign the Google auth request — the service account private key looks invalid.");
    $jwt = $signingInput . '.' . base64UrlEncode($signature);

    $postFields = http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion'  => $jwt,
    ]);

    if (function_exists('curl_init')) {
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postFields,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);
        if ($curlErr) throw new Exception("Google auth connection failed: $curlErr");
    } else {
        if (!ini_get('allow_url_fopen')) {
            throw new Exception("Neither the PHP curl extension nor allow_url_fopen is enabled on this server.");
        }
        $context = stream_context_create(['http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content'       => $postFields,
            'timeout'       => 20,
            'ignore_errors' => true,
        ]]);
        $response = @file_get_contents('https://oauth2.googleapis.com/token', false, $context);
        if ($response === false) {
            $err = error_get_last();
            throw new Exception("Google auth connection failed: " . ($err['message'] ?? 'unknown error'));
        }
        $httpCode = 200;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $httpCode = (int) $m[1];
        }
    }

    $json = json_decode($response, true);
    if ($httpCode < 200 || $httpCode >= 300 || empty($json['access_token'])) {
        throw new Exception("Google auth failed ($httpCode): $response");
    }
    return $json['access_token'];
}

function sendGmailApiEmail($accessToken, $fromEmail, $fromName, $toEmail, $subject, $body, $attachment = null) {
    list($boundary, $mimeBody) = buildMimeBody($body, $attachment);

    $headers = "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <$fromEmail>\r\n";
    $headers .= "To: <$toEmail>\r\n";
    $headers .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= $boundary
        ? "Content-Type: multipart/mixed; boundary=\"$boundary\"\r\n"
        : "Content-Type: text/plain; charset=UTF-8\r\n";

    $rawMessage = base64UrlEncode($headers . "\r\n" . $mimeBody);

    list($httpCode, $response) = httpPostJson(
        'https://gmail.googleapis.com/gmail/v1/users/me/messages/send',
        ['Content-Type: application/json', 'Authorization: Bearer ' . $accessToken],
        json_encode(['raw' => $rawMessage]),
        'Gmail API'
    );
    if ($httpCode < 200 || $httpCode >= 300) throw new Exception("Gmail API error ($httpCode): $response");
    return true;
}

function normalizeWahaChatId($number) {
    $digits = preg_replace('/\D/', '', $number);
    return $digits . '@c.us';
}

// --- DATABASE CONFIGURATION ---
$host = 'localhost';
$db   = 'fee_system';
$user = 'koolkhan';
$pass = 'Mangohair@197'; // Ensure this is correct

$dsn = "mysql:host=$host;dbname=$db;charset=utf8mb4";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
    
    // --- AUTO-CREATE TABLES IF NOT EXIST ---
    $pdo->exec("CREATE TABLE IF NOT EXISTS students (id INT AUTO_INCREMENT PRIMARY KEY, reg_no VARCHAR(50) UNIQUE, name VARCHAR(100), degree VARCHAR(50), batch VARCHAR(50))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fee_structure (id INT AUTO_INCREMENT PRIMARY KEY, degree VARCHAR(50), batch VARCHAR(50), per_cr_fee DECIMAL(10,2) DEFAULT 0, per_course_fee DECIMAL(10,2) DEFAULT 0, reg_fee DECIMAL(10,2) DEFAULT 0, other_fee DECIMAL(10,2) DEFAULT 0, UNIQUE KEY unique_fee (degree, batch))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS enrollments (id INT AUTO_INCREMENT PRIMARY KEY, reg_no VARCHAR(50), name VARCHAR(100), semester VARCHAR(50), cr DECIMAL(10,2), courses INT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS payments (id INT AUTO_INCREMENT PRIMARY KEY, reg_no VARCHAR(50), name VARCHAR(100), semester VARCHAR(50), amount DECIMAL(10,2), date DATE, bank VARCHAR(100))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS discounts (id INT AUTO_INCREMENT PRIMARY KEY, reg_no VARCHAR(50), name VARCHAR(100), term VARCHAR(50), discount DECIMAL(10,2))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS other_charges (id INT AUTO_INCREMENT PRIMARY KEY, reg_no VARCHAR(50), name VARCHAR(100), semester VARCHAR(50), fee_name VARCHAR(100), amount DECIMAL(10,2))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(50) UNIQUE, password VARCHAR(255), role VARCHAR(20), permissions TEXT)");
    // Backs the "stay logged in" remember-me cookie. Kept independent of PHP's
    // own session storage/garbage-collection: on many hosts (Debian/Ubuntu in
    // particular) idle session *files* are swept by a system cron job on a
    // fixed interval from php.ini, which a per-request ini_set() can't override
    // — so a user could still get logged out well under 24h even with the
    // session cookie's own lifetime set correctly. This table lets requireAuth()
    // transparently re-establish $_SESSION['user'] when that happens, as long
    // as the remember-me cookie itself (also good for 24h, sliding) is valid.
    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_tokens (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT,
        token_hash VARCHAR(64) UNIQUE,
        expires_at DATETIME
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS banks (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) UNIQUE, account_no VARCHAR(100))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS vouchers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        challan_no VARCHAR(100),
        reg_no VARCHAR(50),
        name VARCHAR(100),
        program VARCHAR(100),
        sem VARCHAR(50),
        particulars VARCHAR(255),
        amount DECIMAL(10,2) DEFAULT 0,
        bank VARCHAR(100),
        bank_account_no VARCHAR(100),
        bank_branch VARCHAR(150),
        bank_branch_code VARCHAR(50),
        date DATE,
        due_date DATE
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS voucher_particulars (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(150) UNIQUE,
        prefix VARCHAR(50) DEFAULT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        id INT PRIMARY KEY DEFAULT 1,
        waha_url VARCHAR(255), waha_session VARCHAR(100), waha_api_key VARCHAR(255),
        smtp_host VARCHAR(255), smtp_port INT, smtp_username VARCHAR(255), smtp_password VARCHAR(255),
        smtp_from_email VARCHAR(255), smtp_from_name VARCHAR(255)
    )");
    $pdo->exec("INSERT IGNORE INTO settings (id) VALUES (1)");

    // Read-only check for whether a column actually exists, backed by
    // information_schema rather than "SHOW COLUMNS ... LIKE ?". SHOW
    // statements are not reliably supported through MySQL's native prepared
    // statement protocol (this connection uses PDO::ATTR_EMULATE_PREPARES =>
    // false), and querying information_schema with ordinary bound
    // parameters sidesteps that entirely. Cached per request — cheap, but
    // no reason to repeat it for the same table.column within one request.
    function columnExists($pdo, $table, $column, $forceRefresh = false) {
        static $cache = [];
        $key = "$table.$column";
        if ($forceRefresh || !isset($cache[$key])) {
            $stmt = $pdo->prepare(
                "SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1"
            );
            $stmt->execute([$table, $column]);
            $cache[$key] = (bool) $stmt->fetchColumn();
        }
        return $cache[$key];
    }

    // --- BULLETPROOF AUTO-COLUMN ADDER ---
    // This safely forces missing columns into existing tables without crashing
    function ensureColumn($pdo, $table, $column, $definition) {
        if (columnExists($pdo, $table, $column)) return;
        try {
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
            columnExists($pdo, $table, $column, true); // refresh the cache now that it was just added
        } catch (\PDOException $e) {
            // If the DB user lacks ALTER permissions, this fails silently to avoid
            // breaking the whole API on every request — but leave a trace in the PHP
            // error log (visible via most hosting control panels) so a resulting
            // "Unknown column" error elsewhere is diagnosable instead of a mystery.
            error_log("ensureColumn: could not add $table.$column — " . $e->getMessage());
        }
    }

    // Single source of truth for every optional column this app can add on
    // its own — looped over both to attempt the ALTER below and (in the GET
    // handler) to tell an admin exactly which ones didn't take, since that
    // ALTER can silently fail (e.g. no ALTER privilege on this DB user) and
    // otherwise the only symptom is "a feature just doesn't show anything."
    $optionalColumnSpecs = [
        ['payments', 'bank', 'VARCHAR(100) DEFAULT NULL'],
        ['students', 'mobile', 'VARCHAR(50) DEFAULT NULL'],
        ['students', 'email', 'VARCHAR(100) DEFAULT NULL'],
        ['students', 'total_package', 'DECIMAL(10,2) DEFAULT NULL'],
        ['students', 'reference', 'VARCHAR(255) DEFAULT NULL'],
        ['settings', 'brevo_api_key', 'VARCHAR(255) DEFAULT NULL'],
        ['settings', 'google_service_account_json', 'TEXT DEFAULT NULL'],
        ['settings', 'google_delegated_user', 'VARCHAR(255) DEFAULT NULL'],
        ['settings', 'message_template', 'TEXT DEFAULT NULL'],
        ['discounts', 'description', 'TEXT DEFAULT NULL'],
        ['discounts', 'attachment_name', 'VARCHAR(255) DEFAULT NULL'],
        ['discounts', 'attachment_type', 'VARCHAR(100) DEFAULT NULL'],
        ['discounts', 'attachment_data', 'LONGTEXT DEFAULT NULL'],
        ['banks', 'branch', 'VARCHAR(150) DEFAULT NULL'],
        ['banks', 'branch_code', 'VARCHAR(50) DEFAULT NULL'],
        ['vouchers', 'created_by', 'VARCHAR(100) DEFAULT NULL'],
    ];

    try {
        foreach ($optionalColumnSpecs as $spec) {
            ensureColumn($pdo, $spec[0], $spec[1], $spec[2]);
        }
    } catch (\Exception $e) {}

    // Seed Admin if missing
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = 'admin'");
    $stmt->execute();
    if ($stmt->fetchColumn() == 0) {
        $defaultHash = password_hash('123', PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users (username, password, role, permissions) VALUES ('admin', ?, 'admin', '[\"all\"]')");
        $stmt->execute([$defaultHash]);
    }

} catch (\PDOException $e) {
    echo json_encode(['status' => 'error', 'message' => 'DB Connection Failed: ' . $e->getMessage()]);
    exit;
}

// --- FEE ENGINE (shared by clearance + summary endpoints) ---
function normStr($str) {
    if ($str === null || $str === '') return '';
    // Lowercase FIRST, then strip non-alphanumeric — doing it in the other
    // order (as this used to) runs the case-sensitive [^a-z0-9] pattern
    // against the original mixed-case string, so every uppercase letter
    // fails to match "a-z" and gets deleted outright instead of lowercased.
    // That silently collapsed e.g. "BAF052510002" and "MSFP052510002" (and
    // "BAF"/"BSCAF" degree names) down to identical strings, causing
    // discount/fee rows from a completely different degree program to match.
    return preg_replace('/[^a-z0-9]/', '', strtolower((string) $str));
}

function isLoanBank($bank) {
    return strtolower(trim((string) ($bank ?? ''))) === 'loan';
}

function sqlLoanBank() {
    return "LOWER(TRIM(COALESCE(bank, ''))) = 'loan'";
}

function sqlNotLoanBank() {
    return 'NOT (' . sqlLoanBank() . ')';
}

function canonicalRegNo($regNo) {
    if ($regNo === null || $regNo === '') return '';
    // Same fix as normStr(): uppercase FIRST, then strip — otherwise a
    // lowercase-typed reg_no (e.g. "baf052510002") has its letters deleted
    // instead of uppercased, since [^A-Z0-9] doesn't match lowercase "a-z".
    return preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $regNo));
}

function regNoEquals($a, $b) {
    // Full registration number must match exactly (case-insensitive).
    // BSCAF052410025 and BAF052410025 share the same numeric tail but are
    // different degree programs and different students — never partial-match.
    return normStr($a) === normStr($b);
}

function parseDegreeFromRegNo($regNo) {
    $canonical = canonicalRegNo($regNo);
    if ($canonical === '') return '';
    // Degree is everything before the first batch marker "05" (e.g. BSCAF052430051 → BSCAF)
    $pos = strpos($canonical, '05');
    if ($pos === false || $pos === 0) return '';
    return substr($canonical, 0, $pos);
}

/**
 * Session/batch is encoded right after the "05" marker: 2 digits for the
 * year, then 1 digit for the term (e.g. BSCAF052630103 → 05 | 26 | 3 | 0103
 * → Fall 2026). Only term digits 1 (Spring) and 3 (Fall) are recognized
 * today — anything else returns '' so callers don't guess at a value.
 */
function parseBatchFromRegNo($regNo) {
    $canonical = canonicalRegNo($regNo);
    if ($canonical === '') return '';
    $pos = strpos($canonical, '05');
    if ($pos === false || $pos === 0) return '';
    $rest = substr($canonical, $pos + 2);
    if (!preg_match('/^(\d{2})(\d)/', $rest, $m)) return '';
    $termNames = ['1' => 'Spring', '3' => 'Fall'];
    if (!isset($termNames[$m[2]])) return '';
    return $termNames[$m[2]] . ' 20' . $m[1];
}

function regNoStrictMatch($stored, $search) {
    $storedCanonical = canonicalRegNo($stored);
    $searchCanonical = canonicalRegNo($search);
    if ($storedCanonical === '' || $searchCanonical === '') return false;
    if ($storedCanonical !== $searchCanonical) return false;
    $storedDegree = parseDegreeFromRegNo($storedCanonical);
    $searchDegree = parseDegreeFromRegNo($searchCanonical);
    if ($searchDegree !== '' && $storedDegree !== '' && $storedDegree !== $searchDegree) {
        return false;
    }
    return true;
}

function filterEnrollmentsForReg($enrollments, $searchCanonical, $filterSession = '') {
    $filtered = [];
    foreach ($enrollments as $en) {
        if (!regNoStrictMatch($en['reg_no'] ?? '', $searchCanonical)) continue;
        if ($filterSession && strpos(normStr($en['semester'] ?? ''), normStr($filterSession)) === false) continue;
        $filtered[] = $en;
    }

    // Safety net: one row per semester for this exact registration number
    $bySemester = [];
    foreach ($filtered as $en) {
        $semKey = normStr($en['semester'] ?? '');
        if ($semKey === '') continue;
        if (!isset($bySemester[$semKey])) {
            $bySemester[$semKey] = $en;
            continue;
        }
        $currentId = (int) ($bySemester[$semKey]['id'] ?? 0);
        $candidateId = (int) ($en['id'] ?? 0);
        if ($candidateId > $currentId) {
            $bySemester[$semKey] = $en;
        }
    }

    return array_values($bySemester);
}

/** Restore legacy index.html behavior: degree always follows reg_no prefix (BSCAF vs BAF). */
function applyDegreeFromRegNo($student) {
    if (!is_array($student) || empty($student['reg_no'])) return $student;
    $parsed = parseDegreeFromRegNo($student['reg_no']);
    if ($parsed !== '') {
        $student['degree'] = $parsed;
    }
    return $student;
}

/**
 * Unlike degree, batch is only auto-filled when blank — a transferred
 * student's real batch can legitimately differ from what their reg_no
 * implies, so an existing manually-entered value is never overwritten.
 */
function applyBatchFromRegNo($student) {
    if (!is_array($student) || empty($student['reg_no']) || !empty($student['batch'])) return $student;
    $parsed = parseBatchFromRegNo($student['reg_no']);
    if ($parsed !== '') {
        $student['batch'] = $parsed;
    }
    return $student;
}

function applyRegNoDerivedFields($student) {
    return applyBatchFromRegNo(applyDegreeFromRegNo($student));
}

function findStudentByRegNo($pdo, $regNo) {
    $searchCanonical = canonicalRegNo($regNo);
    $cleanReg = normStr($searchCanonical);
    if ($cleanReg === '') return null;

    $searchDegree = parseDegreeFromRegNo($searchCanonical);

    $stmt = $pdo->query("SELECT * FROM students");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (normStr($row['reg_no'] ?? '') !== $cleanReg) continue;

        $rowDegree = parseDegreeFromRegNo($row['reg_no']);
        if ($searchDegree !== '' && $rowDegree !== '' && $searchDegree !== $rowDegree) {
            continue;
        }

        $student = applyRegNoDerivedFields($row);
        $student['reg_no'] = $searchCanonical;
        return $student;
    }

    // Student master missing but exact reg exists in transactional tables
    foreach (['enrollments', 'payments', 'discounts', 'other_charges'] as $table) {
        $tstmt = $pdo->query("SELECT DISTINCT reg_no, name FROM `$table` WHERE reg_no IS NOT NULL AND reg_no <> ''");
        while ($row = $tstmt->fetch(PDO::FETCH_ASSOC)) {
            if (normStr($row['reg_no'] ?? '') !== $cleanReg) continue;
            return applyRegNoDerivedFields([
                'id' => null,
                'reg_no' => $searchCanonical,
                'name' => $row['name'] ?? '',
                'degree' => $searchDegree,
                'batch' => '',
                'mobile' => '',
                'email' => '',
                'total_package' => null,
            ]);
        }
    }

    return null;
}

function getTermRank($sem) {
    $s = strtolower((string) $sem);
    if (strpos($s, 'fall') !== false) return 1;
    if (strpos($s, 'spring') !== false) return 2;
    if (strpos($s, 'summer') !== false) return 3;
    return 4;
}

function matchesTermSet($termNorm, $termSet) {
    foreach ($termSet as $t) {
        if ($t === $termNorm || strpos($t, $termNorm) !== false || strpos($termNorm, $t) !== false) return true;
    }
    return false;
}

function extractSessionParts($sem) {
    $s = strtolower((string) $sem);
    $term = null;
    if (strpos($s, 'fall') !== false) $term = 'fall';
    elseif (strpos($s, 'spring') !== false) $term = 'spring';
    elseif (strpos($s, 'summer') !== false) $term = 'summer';
    $year = null;
    if (preg_match('/(\d{4})/', $s, $m)) {
        $year = $m[1];
    } elseif (preg_match('/(\d{2})/', $s, $m)) {
        $year = '20' . $m[1];
    }
    return [$term, $year];
}

function semestersMatch($a, $b) {
    $a = normStr($a);
    $b = normStr($b);
    if ($a === $b) return true;
    if (strlen($a) > 3 && strpos($b, $a) !== false) return true;
    if (strlen($b) > 3 && strpos($a, $b) !== false) return true;
    [$termA, $yearA] = extractSessionParts($a);
    [$termB, $yearB] = extractSessionParts($b);
    if ($termA && $termB && $yearA && $yearB && $termA === $termB && $yearA === $yearB) return true;
    return false;
}

function findMasterFee($fees, $student) {
    $student = applyRegNoDerivedFields($student);
    $degree = normStr($student['degree'] ?? '');
    $batch = normStr($student['batch'] ?? '');
    // save_fee dedupes on id, not on (degree, batch), so more than one row can
    // exist for the same degree/batch (re-import, or "Add New" instead of
    // "Edit"). Prefer the most recently saved row (highest id) in each match
    // tier, same as findDiscountPct.
    $exact = null;
    foreach ($fees as $f) {
        if (normStr($f['degree']) === $degree && normStr($f['batch']) === $batch) {
            if ($exact === null || (int) ($f['id'] ?? 0) > (int) ($exact['id'] ?? 0)) $exact = $f;
        }
    }
    if ($exact !== null) return $exact;

    $partial = null;
    foreach ($fees as $f) {
        $fb = normStr($f['batch']);
        if (normStr($f['degree']) === $degree && (strpos($batch, $fb) !== false || strpos($fb, $batch) !== false)) {
            if ($partial === null || (int) ($f['id'] ?? 0) > (int) ($partial['id'] ?? 0)) $partial = $f;
        }
    }
    return $partial;
}

function findDiscountRow($discounts, $regNo, $semester) {
    $cleanReg = normStr($regNo);
    // save_discount can leave more than one row for the same reg_no + term
    // (e.g. re-importing, or "Add New" instead of "Edit") since it dedupes
    // on id, not on (reg_no, term). When that happens, the most recently
    // saved row (highest id) should win, not whichever one the query
    // happens to return first.
    $best = null;
    foreach ($discounts as $d) {
        if (normStr($d['reg_no']) !== $cleanReg || !semestersMatch($d['term'], $semester)) continue;
        if ($best === null || (int) ($d['id'] ?? 0) > (int) ($best['id'] ?? 0)) {
            $best = $d;
        }
    }
    return $best;
}

function findDiscountPct($discounts, $regNo, $semester) {
    $row = findDiscountRow($discounts, $regNo, $semester);
    return $row ? (float) ($row['discount'] ?? 0) : 0;
}

// Every table the clearance calculation reads, loaded once.
function loadClearanceData($pdo) {
    return [
        'fees' => $pdo->query("SELECT * FROM fee_structure")->fetchAll(),
        'enrollments' => $pdo->query("SELECT * FROM enrollments")->fetchAll(PDO::FETCH_ASSOC),
        'others' => $pdo->query("SELECT * FROM other_charges")->fetchAll(),
        'discounts' => $pdo->query("SELECT * FROM discounts")->fetchAll(),
        'payments' => $pdo->query("SELECT * FROM payments")->fetchAll(PDO::FETCH_ASSOC),
    ];
}

function computeClearanceReport($pdo, $regNo, $filterSession = '') {
    $searchCanonical = canonicalRegNo($regNo);
    if ($searchCanonical === '') return null;

    $student = findStudentByRegNo($pdo, $searchCanonical);
    if (!$student) return null;

    return computeClearanceFromData($student, $searchCanonical, loadClearanceData($pdo), $filterSession);
}

// The clearance calculation itself. $data comes from loadClearanceData(); the
// batch endpoint passes only this student's rows, which gives the same result.
function computeClearanceFromData($student, $searchCanonical, $data, $filterSession = '') {
    if (!regNoEquals($student['reg_no'], $searchCanonical)) return null;

    $student['reg_no'] = $searchCanonical;
    $student = applyRegNoDerivedFields($student);

    $fees = $data['fees'];
    $masterFee = findMasterFee($fees, $student);

    $enrollments = filterEnrollmentsForReg($data['enrollments'], $searchCanonical, $filterSession);

    $others = $data['others'];
    $discounts = $data['discounts'];
    $studentPayments = [];
    foreach ($data['payments'] as $p) {
        if (regNoStrictMatch($p['reg_no'] ?? '', $searchCanonical)) {
            $studentPayments[] = $p;
        }
    }

    $rows = [];
    $enrolledTermsNorm = [];

    foreach ($enrollments as $en) {
        $enSem = normStr($en['semester']);
        $enrolledTermsNorm[] = $enSem;
        $cr = (float) ($en['cr'] ?? 0);
        $courses = (float) ($en['courses'] ?? 0);
        $tuition = 0; $exam = 0; $other = 0;
        if ($masterFee) {
            $tuition = $cr * (float) ($masterFee['per_cr_fee'] ?? 0);
            $exam = ($courses * (float) ($masterFee['per_course_fee'] ?? 0)) + (float) ($masterFee['other_fee'] ?? 0);
        }
        foreach ($others as $o) {
            if (!regNoStrictMatch($o['reg_no'] ?? '', $searchCanonical)) continue;
            if (semestersMatch($o['semester'], $en['semester'])) $other += (float) ($o['amount'] ?? 0);
        }
        $total = $tuition + $exam + $other;
        $discPct = findDiscountPct($discounts, $student['reg_no'], $en['semester']);
        $discAmt = ($tuition * $discPct) / 100;
        $netFee = $total - $discAmt;
        $totalPaid = 0;
        foreach ($studentPayments as $p) {
            if (semestersMatch($p['semester'], $en['semester'])) $totalPaid += (float) ($p['amount'] ?? 0);
        }
        $rows[] = [
            'semester' => $en['semester'], 'cr' => $cr, 'courses' => $courses,
            'tuition' => $tuition, 'exam' => $exam, 'reg' => 0, 'other' => $other,
            'total' => $total, 'discPct' => $discPct, 'discAmt' => $discAmt,
            'netFee' => $netFee, 'totalPaid' => $totalPaid, 'balance' => $netFee - $totalPaid,
        ];
    }

    $enrolledSet = array_unique($enrolledTermsNorm);
    foreach ($others as $rule) {
        if (strpos(normStr($rule['fee_name']), 'gap') === false) continue;
        if (!empty($rule['reg_no']) && !regNoStrictMatch($rule['reg_no'], $searchCanonical)) continue;
        $ruleTerm = normStr($rule['semester']);
        if ($filterSession && strpos($ruleTerm, normStr($filterSession)) === false) continue;
        if (matchesTermSet($ruleTerm, $enrolledSet)) continue;
        $amount = (float) ($rule['amount'] ?? 0);
        $totalPaid = 0;
        foreach ($studentPayments as $p) {
            if (semestersMatch($p['semester'], $rule['semester'])) $totalPaid += (float) ($p['amount'] ?? 0);
        }
        $rows[] = [
            'semester' => $rule['semester'], 'cr' => 0, 'courses' => 0,
            'tuition' => 0, 'exam' => 0, 'reg' => 0, 'other' => $amount, 'total' => $amount,
            'discPct' => 0, 'discAmt' => 0, 'netFee' => $amount, 'totalPaid' => $totalPaid,
            'balance' => $amount - $totalPaid, 'isGapFee' => true, 'feeName' => $rule['fee_name'],
        ];
        $enrolledSet[] = $ruleTerm;
    }

    $gapTerms = [];
    foreach ($rows as $r) {
        if (!empty($r['isGapFee'])) $gapTerms[] = normStr($r['semester']);
    }

    // A term with no enrollment can still have real charges or payments
    // against it — an Other Charges entry that isn't named as a Gap Fee (that
    // already got its own row above), or a payment with nothing to match it
    // to. Both need to show up here, combined into one row per term, or a
    // charge entered for a withdrawn/skipped semester would silently vanish
    // from the report instead of appearing as a balance.
    $uncovered = [];
    foreach ($others as $o) {
        if (!regNoStrictMatch($o['reg_no'] ?? '', $searchCanonical)) continue;
        if (strpos(normStr($o['fee_name']), 'gap') !== false) continue;
        $oSem = normStr($o['semester']);
        if ($filterSession && strpos($oSem, normStr($filterSession)) === false) continue;
        if (matchesTermSet($oSem, $enrolledSet) || matchesTermSet($oSem, $gapTerms)) continue;
        if (!isset($uncovered[$oSem])) $uncovered[$oSem] = ['semester' => $o['semester'], 'other' => 0, 'paid' => 0];
        $uncovered[$oSem]['other'] += (float) ($o['amount'] ?? 0);
    }
    foreach ($studentPayments as $p) {
        $pSem = normStr($p['semester']);
        if ($filterSession && strpos($pSem, normStr($filterSession)) === false) continue;
        if (matchesTermSet($pSem, $enrolledSet) || matchesTermSet($pSem, $gapTerms)) continue;
        if (!isset($uncovered[$pSem])) $uncovered[$pSem] = ['semester' => $p['semester'], 'other' => 0, 'paid' => 0];
        $uncovered[$pSem]['paid'] += (float) ($p['amount'] ?? 0);
    }
    foreach ($uncovered as $u) {
        $rows[] = [
            'semester' => $u['semester'], 'cr' => 0, 'courses' => 0,
            'tuition' => 0, 'exam' => 0, 'reg' => 0, 'other' => $u['other'], 'total' => $u['other'],
            'discPct' => 0, 'discAmt' => 0, 'netFee' => $u['other'], 'totalPaid' => $u['paid'],
            'balance' => $u['other'] - $u['paid'], 'isPaymentOnly' => true,
        ];
    }

    $summary = ['total' => 0, 'fa' => 0, 'paid' => 0, 'balance' => 0, 'cr' => 0, 'courses' => 0];
    foreach ($rows as $r) {
        $summary['total'] += $r['total'];
        $summary['fa'] += $r['discAmt'];
        $summary['paid'] += $r['totalPaid'];
        $summary['balance'] += $r['balance'];
        $summary['cr'] += (float) ($r['cr'] ?? 0);
        $summary['courses'] += (float) ($r['courses'] ?? 0);
    }

    return [
        'student' => $student,
        'rows' => $rows,
        'summary' => $summary,
        'masterFeeFound' => (bool) $masterFee,
        'masterFee' => $masterFee,
    ];
}

// Net balance (as on the clearance report) for many registration numbers at once.
// Returns [canonical reg_no => balance] for the students SCS knows.
function computeBalancesForRegNos($pdo, $regNos) {
    $data = loadClearanceData($pdo);

    // Bucket every table by student so each student only scans its own rows.
    // Strict reg matching is exact canonical equality, so the buckets hold
    // exactly the rows the single-student calculation would pick.
    $byCanonical = function ($rows) {
        $out = [];
        foreach ($rows as $r) {
            $k = canonicalRegNo($r['reg_no'] ?? '');
            if ($k !== '') $out[$k][] = $r;
        }
        return $out;
    };
    $enrollmentsBy = $byCanonical($data['enrollments']);
    $paymentsBy = $byCanonical($data['payments']);
    $discountsBy = $byCanonical($data['discounts']);
    // Gap-fee rules with no reg_no apply to everyone; keep table order with the student's own rows.
    $othersBy = [];
    $sharedGap = [];
    foreach ($data['others'] as $i => $o) {
        // Same empty() test the single-student gap-fee loop uses.
        if (empty($o['reg_no'])) {
            if (strpos(normStr($o['fee_name'] ?? ''), 'gap') !== false) $sharedGap[$i] = $o;
            continue;
        }
        $k = canonicalRegNo($o['reg_no']);
        if ($k !== '') $othersBy[$k][$i] = $o;
    }

    $students = [];
    foreach ($pdo->query("SELECT * FROM students")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $k = canonicalRegNo($row['reg_no'] ?? '');
        if ($k !== '' && !isset($students[$k])) $students[$k] = $row;
    }

    $balances = [];
    foreach ($regNos as $regNo) {
        $reg = canonicalRegNo($regNo);
        if ($reg === '' || isset($balances[$reg])) continue;

        if (isset($students[$reg])) {
            $student = applyRegNoDerivedFields($students[$reg]);
        } elseif (isset($enrollmentsBy[$reg]) || isset($paymentsBy[$reg]) || isset($discountsBy[$reg]) || isset($othersBy[$reg])) {
            // Same fallback as findStudentByRegNo(): known only from transactions.
            $student = applyRegNoDerivedFields(['reg_no' => $reg, 'degree' => parseDegreeFromRegNo($reg), 'batch' => '']);
        } else {
            continue;
        }
        $student['reg_no'] = $reg;

        $others = ($othersBy[$reg] ?? []) + $sharedGap;
        ksort($others);
        $report = computeClearanceFromData($student, $reg, [
            'fees' => $data['fees'],
            'enrollments' => $enrollmentsBy[$reg] ?? [],
            'others' => array_values($others),
            'discounts' => $discountsBy[$reg] ?? [],
            'payments' => $paymentsBy[$reg] ?? [],
        ]);
        if ($report) $balances[$reg] = round((float) $report['summary']['balance'], 2);
    }
    return $balances;
}

// Server-to-server endpoint for the admit card app (admitcard.uolcc.edu.pk).
// Authenticated by the key in admit_api_key.php (not in git), sent as X-Api-Key.
function handleAdmitBalances($pdo, $data) {
    $keyFile = __DIR__ . '/admit_api_key.php';
    $expected = is_file($keyFile) ? trim((string) (include $keyFile)) : '';
    $sent = trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
    if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Invalid API key']);
        return;
    }
    $regNos = $data['reg_nos'] ?? [];
    if (!is_array($regNos) || count($regNos) > 2000) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'reg_nos must be a list of at most 2000']);
        return;
    }
    try {
        $balances = computeBalancesForRegNos($pdo, array_map('strval', $regNos));
        echo json_encode(['status' => 'success', 'balances' => $balances ?: new stdClass()]);
    } catch (Exception $e) {
        error_log('admit_balances: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Could not compute balances']);
    }
}

function computeSummaryReport($pdo, $filterSession = '') {
    $students = $pdo->query("SELECT * FROM students")->fetchAll();
    $studentMap = [];
    foreach ($students as $s) $studentMap[normStr($s['reg_no'])] = applyRegNoDerivedFields($s);

    $fees = $pdo->query("SELECT * FROM fee_structure")->fetchAll();
    $others = $pdo->query("SELECT * FROM other_charges")->fetchAll();
    $discounts = $pdo->query("SELECT * FROM discounts")->fetchAll();
    $payments = $pdo->query("SELECT * FROM payments")->fetchAll();
    $enrollments = $pdo->query("SELECT * FROM enrollments")->fetchAll();

    $otherChargesMap = [];
    foreach ($others as $o) {
        $k = normStr($o['reg_no']) . '_' . normStr($o['semester']);
        $otherChargesMap[$k] = ($otherChargesMap[$k] ?? 0) + (float) ($o['amount'] ?? 0);
    }
    $paymentsMap = [];
    foreach ($payments as $p) {
        $r = normStr($p['reg_no']);
        if (!isset($paymentsMap[$r])) $paymentsMap[$r] = [];
        $paymentsMap[$r][] = $p;
    }
    // findDiscountPct/findMasterFee just scan whatever array they're handed —
    // bucketing discounts by reg_no and fees by degree up front (same idea as
    // paymentsMap above) turns each enrollment's lookup into a scan of a
    // handful of rows instead of the full table. With thousands of
    // enrollments this is the difference between a couple hundred thousand
    // comparisons and tens of millions.
    $discountsByReg = [];
    foreach ($discounts as $d) {
        $discountsByReg[normStr($d['reg_no'])][] = $d;
    }
    $feesByDegree = [];
    foreach ($fees as $f) {
        $feesByDegree[normStr($f['degree'])][] = $f;
    }

    $summary = [];
    $sessionDetailsMap = [];

    foreach ($enrollments as $en) {
        $sem = $en['semester'];
        $semKey = normStr($sem);
        if ($filterSession && strpos($semKey, normStr($filterSession)) === false) continue;
        if (!isset($summary[$semKey])) {
            $summary[$semKey] = ['session' => $sem, 'enrolled' => [], 'charged' => 0, 'discount' => 0, 'other' => 0, 'exam' => 0, 'paid' => 0];
            $sessionDetailsMap[$semKey] = [];
        }
        $regNorm = normStr($en['reg_no']);
        $summary[$semKey]['enrolled'][$regNorm] = true;

        $student = $studentMap[$regNorm] ?? null;
        $tuition = 0; $exam = 0; $otherBase = 0; $total = 0;
        if ($student) {
            $fee = findMasterFee($feesByDegree[normStr($student['degree'] ?? '')] ?? [], $student);
            if ($fee) {
                $cr = (float) ($en['cr'] ?? 0);
                $courses = (float) ($en['courses'] ?? 0);
                $tuition = $cr * (float) ($fee['per_cr_fee'] ?? 0);
                $exam = $courses * (float) ($fee['per_course_fee'] ?? 0);
                $otherBase = (float) ($fee['other_fee'] ?? 0);
                $total = $tuition + $exam + (float) ($fee['reg_fee'] ?? 0) + $otherBase;
            }
        }
        $specificOther = $otherChargesMap[$regNorm . '_' . $semKey] ?? 0;
        $other = $otherBase + $specificOther;
        $total += $specificOther;

        $discPct = findDiscountPct($discountsByReg[$regNorm] ?? [], $en['reg_no'], $sem);
        $discAmt = ($tuition * $discPct) / 100;

        $studentPaid = 0;
        foreach ($paymentsMap[$regNorm] ?? [] as $p) {
            if (semestersMatch($p['semester'], $sem)) $studentPaid += (float) ($p['amount'] ?? 0);
        }

        $summary[$semKey]['charged'] += $total;
        $summary[$semKey]['discount'] += $discAmt;
        $summary[$semKey]['other'] += $other;
        $summary[$semKey]['exam'] += $exam;

        $sessionDetailsMap[$semKey][] = [
            'reg_no' => $en['reg_no'], 'name' => $en['name'],
            'courses' => $en['courses'], 'cr' => $en['cr'],
            'tuition' => $tuition, 'exam' => $exam, 'other' => $other,
            'discount' => $discAmt, 'paid' => $studentPaid,
            'balance' => ($total - $discAmt) - $studentPaid,
        ];
    }

    foreach ($payments as $p) {
        $pSem = normStr($p['semester']);
        if ($filterSession && strpos($pSem, normStr($filterSession)) === false) continue;
        $targetKey = null;
        foreach (array_keys($summary) as $key) {
            if (semestersMatch($pSem, $key)) { $targetKey = $key; break; }
        }
        if ($targetKey) $summary[$targetKey]['paid'] += (float) ($p['amount'] ?? 0);
    }

    $result = [];
    foreach ($summary as $semKey => $s) {
        $result[] = [
            'session' => $s['session'],
            'enrolled' => count($s['enrolled']),
            'charged' => $s['charged'],
            'discount' => $s['discount'],
            'other' => $s['other'],
            'exam' => $s['exam'],
            'paid' => $s['paid'],
            'balance' => ($s['charged'] - $s['discount']) - $s['paid'],
            'details' => $sessionDetailsMap[$semKey] ?? [],
        ];
    }

    usort($result, function ($a, $b) {
        $yearA = (int) preg_replace('/\D/', '', $a['session']);
        $yearB = (int) preg_replace('/\D/', '', $b['session']);
        if ($yearA !== $yearB) return $yearA - $yearB;
        return getTermRank($a['session']) - getTermRank($b['session']);
    });

    return $result;
}

function tableConfig($tab) {
    $map = [
        'students'    => ['table' => 'students', 'searchCols' => ['reg_no', 'name', 'degree', 'batch', 'mobile', 'email'], 'orderCol' => 'id'],
        'fees'        => ['table' => 'fee_structure', 'searchCols' => ['degree', 'batch'], 'orderCol' => 'id'],
        'enrollments' => ['table' => 'enrollments', 'searchCols' => ['reg_no', 'name', 'semester'], 'orderCol' => 'id'],
        // Payments tab lists all payment rows (including Other Bank / Loan), matching legacy index.html.
        'payments'    => ['table' => 'payments', 'searchCols' => ['reg_no', 'name', 'semester', 'bank'], 'orderCol' => 'id'],
        'loans'       => ['table' => 'payments', 'searchCols' => ['reg_no', 'name', 'semester'], 'where' => sqlLoanBank(), 'orderCol' => 'id'],
        'discounts'   => ['table' => 'discounts', 'searchCols' => ['reg_no', 'name', 'term'], 'orderCol' => 'id'],
        'others'      => ['table' => 'other_charges', 'searchCols' => ['reg_no', 'name', 'semester', 'fee_name'], 'orderCol' => 'id'],
        'banks'       => ['table' => 'banks', 'searchCols' => ['name', 'account_no'], 'orderCol' => 'id'],
        'vouchers'    => ['table' => 'vouchers', 'searchCols' => ['challan_no', 'reg_no', 'name', 'particulars'], 'orderCol' => 'id'],
        'users'       => ['table' => 'users', 'searchCols' => ['username', 'role'], 'orderCol' => 'id'],
    ];
    return $map[$tab] ?? null;
}

function fetchTablePage($pdo, $tab, $page, $limit, $search, $sortKey, $sortDir, $dateFrom, $dateTo) {
    $cfg = tableConfig($tab);
    if (!$cfg) throw new Exception("Invalid table: $tab");

    $table = $cfg['table'];
    $where = [$cfg['where'] ?? '1=1'];
    $params = [];

    if ($search !== '') {
        $likes = [];
        foreach ($cfg['searchCols'] as $col) {
            $likes[] = "UPPER(`$col`) LIKE UPPER(?)";
            $params[] = '%' . $search . '%';
        }
        $where[] = '(' . implode(' OR ', $likes) . ')';
    }

    if (($tab === 'loans' || $tab === 'payments') && $dateFrom) {
        $where[] = '`date` >= ?';
        $params[] = $dateFrom;
    }
    if (($tab === 'loans' || $tab === 'payments') && $dateTo) {
        $where[] = '`date` <= ?';
        $params[] = $dateTo;
    }

    $whereSql = implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $allowedSort = array_merge($cfg['searchCols'], ['id', 'amount', 'date', 'due_date', 'cr', 'courses', 'discount', 'per_cr_fee', 'per_course_fee']);
    $orderCol = in_array($sortKey, $allowedSort, true) ? $sortKey : $cfg['orderCol'];
    $orderDir = strtolower($sortDir) === 'asc' ? 'ASC' : 'DESC';
    $offset = max(0, ($page - 1) * $limit);

    // attachment_data can be a few MB per row — never pull it into a bulk list;
    // expose only whether one exists, and fetch the actual file separately
    // (get_discount_attachment) only when a specific row's attachment is opened.
    // Built defensively: ensureColumn()'s ALTER can silently fail (e.g. no
    // ALTER privilege on this DB user), so only reference a column here once
    // columnExists() confirms it's actually there — otherwise this whole tab
    // would hard-fail with "Unknown column" instead of just not showing the
    // new fields yet.
    $selectCols = '*';
    if ($tab === 'discounts') {
        $discountCols = ['`id`', '`reg_no`', '`name`', '`term`', '`discount`'];
        if (columnExists($pdo, 'discounts', 'description')) $discountCols[] = '`description`';
        if (columnExists($pdo, 'discounts', 'attachment_name')) $discountCols[] = '`attachment_name`';
        if (columnExists($pdo, 'discounts', 'attachment_type')) $discountCols[] = '`attachment_type`';
        $discountCols[] = columnExists($pdo, 'discounts', 'attachment_data')
            ? '(`attachment_data` IS NOT NULL) AS `has_attachment`'
            : '0 AS `has_attachment`';
        $selectCols = implode(', ', $discountCols);
    }
    $stmt = $pdo->prepare("SELECT $selectCols FROM `$table` WHERE $whereSql ORDER BY `$orderCol` $orderDir LIMIT $limit OFFSET $offset");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    if ($tab === 'students') {
        foreach ($rows as &$row) {
            $row = applyRegNoDerivedFields($row);
        }
        unset($row);
    }

    if ($tab === 'users') {
        foreach ($rows as &$u) {
            $u['permissions'] = json_decode($u['permissions'] ?? '[]');
            unset($u['password']);
        }
    }

    // Payments and Other Bank (loans — same table, filtered) show who referred
    // the student, looked up from the students table rather than re-entered
    // per payment — one extra query for just this page's reg_nos, not a join
    // against the whole (12k+ row) payments table.
    if (($tab === 'payments' || $tab === 'loans') && columnExists($pdo, 'students', 'reference')) {
        $regNos = [];
        foreach ($rows as $row) {
            if (!empty($row['reg_no'])) $regNos[normStr($row['reg_no'])] = $row['reg_no'];
        }
        if ($regNos) {
            $placeholders = implode(', ', array_fill(0, count($regNos), '?'));
            $refStmt = $pdo->prepare("SELECT reg_no, reference FROM students WHERE reg_no IN ($placeholders)");
            $refStmt->execute(array_values($regNos));
            $refMap = [];
            foreach ($refStmt->fetchAll() as $s) {
                $refMap[normStr($s['reg_no'])] = $s['reference'];
            }
            foreach ($rows as &$row) {
                $row['student_reference'] = $refMap[normStr($row['reg_no'] ?? '')] ?? '';
            }
            unset($row);
        }
    }

    $stats = null;
    $loanSemesterStats = null;
    if ($tab === 'payments' || $tab === 'loans') {
        $loanSql = sqlLoanBank();
        $statsStmt = $pdo->prepare("SELECT
            COALESCE(SUM(amount), 0) AS total,
            COALESCE(SUM(CASE WHEN bank IS NOT NULL AND bank <> '' AND bank <> 'Cash' AND NOT ($loanSql) THEN amount ELSE 0 END), 0) AS bank,
            COALESCE(SUM(CASE WHEN bank IS NULL OR bank = '' OR bank = 'Cash' OR ($loanSql) THEN amount ELSE 0 END), 0) AS cash
            FROM `$table` WHERE $whereSql");
        $statsStmt->execute($params);
        $stats = $statsStmt->fetch();
    }
    if ($tab === 'loans') {
        $semStmt = $pdo->prepare("SELECT semester, COALESCE(SUM(amount), 0) AS total, COUNT(*) AS count
            FROM `$table` WHERE $whereSql GROUP BY semester");
        $semStmt->execute($params);
        $loanSemesterStats = $semStmt->fetchAll();
        usort($loanSemesterStats, function ($a, $b) {
            $yearA = (int) preg_replace('/\D/', '', $a['semester'] ?? '');
            $yearB = (int) preg_replace('/\D/', '', $b['semester'] ?? '');
            if ($yearA !== $yearB) return $yearA - $yearB;
            return getTermRank($a['semester']) - getTermRank($b['semester']);
        });
    }

    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'limit' => $limit, 'stats' => $stats, 'loanSemesterStats' => $loanSemesterStats];
}

// --- HELPER: Date Formatter ---
function formatDateForDB($dateString) {
    if (empty($dateString)) return date('Y-m-d');
    $timestamp = strtotime($dateString);
    if ($timestamp === false) return date('Y-m-d');
    return date('Y-m-d', $timestamp);
}

// --- HANDLE REQUESTS ---
$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true);

// Admit card app: API key instead of a login session.
if ($method === 'POST' && ($input['action'] ?? '') === 'admit_balances') {
    handleAdmitBalances($pdo, $input['data'] ?? []);
    exit;
}

// GET Request: lightweight meta (counts + reference data)
if ($method === 'GET') {
    requireAuth();
    try {
        $mode = $_GET['mode'] ?? 'meta';
        if ($mode === 'full') {
            // Legacy: full dump (avoid for large datasets)
            $data = [
                'students'    => $pdo->query("SELECT * FROM students ORDER BY id DESC")->fetchAll(),
                'fees'        => $pdo->query("SELECT * FROM fee_structure ORDER BY id DESC")->fetchAll(),
                'enrollments' => $pdo->query("SELECT * FROM enrollments ORDER BY id DESC")->fetchAll(),
                'payments'    => $pdo->query("SELECT * FROM payments ORDER BY id DESC")->fetchAll(),
                'discounts'   => $pdo->query("SELECT * FROM discounts ORDER BY id DESC")->fetchAll(),
                'others'      => $pdo->query("SELECT * FROM other_charges ORDER BY id DESC")->fetchAll(),
                'users'       => $pdo->query("SELECT * FROM users ORDER BY id DESC")->fetchAll(),
                'banks'       => $pdo->query("SELECT * FROM banks ORDER BY id DESC")->fetchAll()
            ];
            foreach ($data['users'] as &$u) {
                $u['permissions'] = json_decode($u['permissions'] ?? '[]');
                unset($u['password']);
            }
            echo json_encode($data);
            exit;
        }

        $sessions = $pdo->query("SELECT DISTINCT semester FROM enrollments WHERE semester IS NOT NULL AND semester <> ''")->fetchAll(PDO::FETCH_COLUMN);
        usort($sessions, function ($a, $b) {
            $yearA = (int) preg_replace('/\D/', '', $a);
            $yearB = (int) preg_replace('/\D/', '', $b);
            if ($yearA !== $yearB) return $yearA - $yearB;
            return getTermRank($a) - getTermRank($b);
        });

        $users = [];
        if (($_SESSION['user']['role'] ?? '') === 'admin') {
            $users = $pdo->query("SELECT id, username, role, permissions FROM users ORDER BY id DESC")->fetchAll();
            foreach ($users as &$u) {
                $u['permissions'] = json_decode($u['permissions'] ?? '[]');
            }
        }

        $counts = [
                'students'    => (int) $pdo->query("SELECT COUNT(*) FROM students")->fetchColumn(),
                'fees'        => (int) $pdo->query("SELECT COUNT(*) FROM fee_structure")->fetchColumn(),
                'enrollments' => (int) $pdo->query("SELECT COUNT(*) FROM enrollments")->fetchColumn(),
                'payments'    => (int) $pdo->query("SELECT COUNT(*) FROM payments")->fetchColumn(),
                'loans'       => (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE ' . sqlLoanBank())->fetchColumn(),
                'discounts'   => (int) $pdo->query("SELECT COUNT(*) FROM discounts")->fetchColumn(),
                'others'      => (int) $pdo->query("SELECT COUNT(*) FROM other_charges")->fetchColumn(),
                'banks'       => (int) $pdo->query("SELECT COUNT(*) FROM banks")->fetchColumn(),
                'vouchers'    => (int) $pdo->query("SELECT COUNT(*) FROM vouchers")->fetchColumn(),
            ];
        $schemaWarnings = [];
        if (($_SESSION['user']['role'] ?? '') === 'admin') {
            $counts['users'] = (int) $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

            // Tell an admin directly when an optional column's auto-migration
            // didn't take (e.g. the DB user has no ALTER privilege) — otherwise
            // the only visible symptom is a feature that quietly shows nothing,
            // which is exactly what happened before this existed.
            foreach ($optionalColumnSpecs as $spec) {
                if (!columnExists($pdo, $spec[0], $spec[1])) {
                    $schemaWarnings[] = "ALTER TABLE `{$spec[0]}` ADD COLUMN `{$spec[1]}` {$spec[2]};";
                }
            }
        }

        echo json_encode([
            'status' => 'success',
            'fees' => $pdo->query("SELECT * FROM fee_structure ORDER BY id DESC")->fetchAll(),
            'banks' => $pdo->query("SELECT * FROM banks ORDER BY id DESC")->fetchAll(),
            'particulars' => $pdo->query("SELECT * FROM voucher_particulars ORDER BY name ASC")->fetchAll(),
            'sessions' => array_values($sessions),
            'users' => $users,
            'counts' => $counts,
            'schemaWarnings' => $schemaWarnings,
        ]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

// POST Request: Actions (Save/Delete)
if ($method === 'POST' && isset($input['action'])) {
    $action = $input['action'];
    $data   = $input['data'] ?? [];
    $id     = $input['id'] ?? null;

    // --- LOGIN / LOGOUT (do not require an existing session) ---
    if ($action === 'login') {
        try {
            $username = $data['username'] ?? '';
            $password = $data['password'] ?? '';
            $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
            $stmt->execute([$username]);
            $u = $stmt->fetch();

            $valid = $u && password_verify($password, $u['password']);

            // One-time transparent upgrade path for pre-existing plaintext passwords
            if (!$valid && $u && hash_equals((string) $u['password'], (string) $password)) {
                $valid = true;
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $upd = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
                $upd->execute([$newHash, $u['id']]);
            }

            if ($valid) {
                $sessionUser = [
                    'id'          => $u['id'],
                    'username'    => $u['username'],
                    'role'        => $u['role'],
                    'permissions' => json_decode($u['permissions'] ?? '[]'),
                ];
                $_SESSION['user'] = $sessionUser;

                $rawToken = bin2hex(random_bytes(32));
                $expiresAt = time() + REMEMBER_TOKEN_LIFETIME;
                $ins = $pdo->prepare("INSERT INTO auth_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)");
                $ins->execute([$u['id'], hash('sha256', $rawToken), date('Y-m-d H:i:s', $expiresAt)]);
                setRememberCookie($rawToken, $expiresAt);

                echo json_encode(['status' => 'success', 'user' => $sessionUser]);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Invalid username or password']);
            }
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => 'Login failed']);
        }
        exit;
    }

    if ($action === 'logout') {
        if (!empty($_COOKIE[REMEMBER_COOKIE_NAME])) {
            try {
                $del = $pdo->prepare("DELETE FROM auth_tokens WHERE token_hash = ?");
                $del->execute([hash('sha256', $_COOKIE[REMEMBER_COOKIE_NAME])]);
            } catch (\Exception $e) {
                // Best-effort — still proceed with logging out below.
            }
        }
        clearRememberCookie();
        $_SESSION = [];
        session_destroy();
        echo json_encode(['status' => 'success']);
        exit;
    }

    requireAuth();

    if ($action === 'change_password') {
        try {
            $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
            $stmt->execute([$_SESSION['user']['id']]);
            $row = $stmt->fetch();
            if (!$row || !password_verify($data['current'] ?? '', $row['password'])) {
                echo json_encode(['status' => 'error', 'message' => 'Incorrect current password']);
                exit;
            }
            $newHash = password_hash($data['new'] ?? '', PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
            $stmt->execute([$newHash, $_SESSION['user']['id']]);
            echo json_encode(['status' => 'success']);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'get_settings') {
        requireAdmin();
        $row = $pdo->query("SELECT * FROM settings WHERE id = 1")->fetch();
        if ($row) {
            $row['has_waha_api_key'] = !empty($row['waha_api_key']);
            $row['has_smtp_password'] = !empty($row['smtp_password']);
            $row['has_brevo_api_key'] = !empty($row['brevo_api_key']);
            $row['has_google_service_account'] = !empty($row['google_service_account_json']);
            unset($row['waha_api_key'], $row['smtp_password'], $row['brevo_api_key'], $row['google_service_account_json']);
        }
        echo json_encode(['status' => 'success', 'settings' => $row]);
        exit;
    }

    if ($action === 'save_settings') {
        requireAdmin();
        try {
            $current = $pdo->query("SELECT * FROM settings WHERE id = 1")->fetch();
            $wahaApiKey = !empty($data['waha_api_key']) ? $data['waha_api_key'] : $current['waha_api_key'];
            $smtpPassword = !empty($data['smtp_password']) ? $data['smtp_password'] : $current['smtp_password'];
            $brevoApiKey = !empty($data['brevo_api_key']) ? $data['brevo_api_key'] : $current['brevo_api_key'];
            $googleServiceAccountJson = !empty($data['google_service_account_json']) ? $data['google_service_account_json'] : $current['google_service_account_json'];

            $stmt = $pdo->prepare("UPDATE settings SET
                waha_url = ?, waha_session = ?, waha_api_key = ?,
                smtp_host = ?, smtp_port = ?, smtp_username = ?, smtp_password = ?,
                smtp_from_email = ?, smtp_from_name = ?, brevo_api_key = ?,
                google_service_account_json = ?, google_delegated_user = ?, message_template = ?
                WHERE id = 1");
            $stmt->execute([
                $data['waha_url'] ?? '', $data['waha_session'] ?? '', $wahaApiKey,
                $data['smtp_host'] ?? '', $data['smtp_port'] ?? null, $data['smtp_username'] ?? '', $smtpPassword,
                $data['smtp_from_email'] ?? '', $data['smtp_from_name'] ?? '', $brevoApiKey,
                $googleServiceAccountJson, $data['google_delegated_user'] ?? '', $data['message_template'] ?? '',
            ]);
            echo json_encode(['status' => 'success']);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'fetch_table') {
        try {
            $tab = $data['table'] ?? '';
            if ($tab === 'users') {
                requireAdmin();
            }
            $page = max(1, (int) ($data['page'] ?? 1));
            $limit = min(500, max(1, (int) ($data['limit'] ?? 100)));
            $search = trim($data['search'] ?? '');
            $sortKey = $data['sortKey'] ?? 'id';
            $sortDir = $data['sortDir'] ?? 'desc';
            $dateFrom = $data['dateFrom'] ?? '';
            $dateTo = $data['dateTo'] ?? '';
            $result = fetchTablePage($pdo, $tab, $page, $limit, $search, $sortKey, $sortDir, $dateFrom, $dateTo);
            echo json_encode(['status' => 'success'] + $result);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'get_clearance') {
        try {
            $regNo = canonicalRegNo(trim($data['reg_no'] ?? ''));
            $filterSession = trim($data['filter_session'] ?? '');
            if (!$regNo) throw new Exception('Registration number is required');
            $report = computeClearanceReport($pdo, $regNo, $filterSession);
            if (!$report) throw new Exception('Student not found');
            echo json_encode(['status' => 'success', 'report' => $report]);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'get_summary') {
        try {
            $filterSession = trim($data['filter_session'] ?? '');
            echo json_encode(['status' => 'success', 'summary' => computeSummaryReport($pdo, $filterSession)]);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'search_students') {
        try {
            $q = trim($data['q'] ?? '');
            $limit = min(50, max(1, (int) ($data['limit'] ?? 20)));
            if ($q === '') {
                echo json_encode(['status' => 'success', 'students' => []]);
                exit;
            }
            $like = '%' . $q . '%';
            $stmt = $pdo->prepare("SELECT reg_no, name, degree, batch, mobile, email FROM students
                WHERE UPPER(reg_no) LIKE UPPER(?) OR UPPER(name) LIKE UPPER(?) ORDER BY id DESC LIMIT $limit");
            $stmt->execute([$like, $like]);
            echo json_encode(['status' => 'success', 'students' => $stmt->fetchAll()]);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'lookup_student') {
        try {
            $regNo = canonicalRegNo(trim($data['reg_no'] ?? ''));
            $row = $regNo ? findStudentByRegNo($pdo, $regNo) : null;
            if ($row) {
                unset($row['id'], $row['total_package']);
            }
            echo json_encode(['status' => 'success', 'student' => $row ?: null]);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'get_next_voucher_number') {
        try {
            $prefix = trim($data['prefix'] ?? '');
            if ($prefix === '') throw new Exception("Prefix is required");
            $stmt = $pdo->prepare("SELECT challan_no FROM vouchers WHERE challan_no LIKE ?");
            $stmt->execute([$prefix . '-%']);
            $max = 0;
            $digits = 3;
            foreach ($stmt->fetchAll() as $row) {
                $rest = substr($row['challan_no'], strlen($prefix) + 1);
                if ($rest !== '' && ctype_digit($rest)) {
                    $max = max($max, (int) $rest);
                    $digits = max($digits, strlen($rest));
                }
            }
            $challanNo = $prefix . '-' . str_pad((string) ($max + 1), $digits, '0', STR_PAD_LEFT);
            echo json_encode(['status' => 'success', 'challanNo' => $challanNo]);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'get_discount_attachment') {
        try {
            $discountId = (int) ($data['id'] ?? 0);
            if ($discountId <= 0) throw new Exception("Invalid discount id");
            if (!columnExists($pdo, 'discounts', 'attachment_data')) {
                echo json_encode(['status' => 'error', 'message' => 'No attachment found']);
                exit;
            }
            $stmt = $pdo->prepare("SELECT attachment_name, attachment_type, attachment_data FROM discounts WHERE id = ?");
            $stmt->execute([$discountId]);
            $row = $stmt->fetch();
            if (!$row || empty($row['attachment_data'])) {
                echo json_encode(['status' => 'error', 'message' => 'No attachment found']);
                exit;
            }
            echo json_encode([
                'status' => 'success',
                'name' => $row['attachment_name'],
                'mimeType' => $row['attachment_type'],
                'dataUrl' => 'data:' . $row['attachment_type'] . ';base64,' . $row['attachment_data'],
            ]);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'get_import_index') {
        try {
            $type = $data['type'] ?? '';
            $rows = [];
            switch ($type) {
                case 'students':
                    $rows = $pdo->query("SELECT reg_no, name, degree, batch, mobile, email, total_package FROM students")->fetchAll();
                    break;
                case 'fees':
                    $rows = $pdo->query("SELECT degree, batch FROM fee_structure")->fetchAll();
                    break;
                case 'payments':
                    $rows = $pdo->query('SELECT reg_no, semester, amount, date, bank FROM payments WHERE ' . sqlNotLoanBank())->fetchAll();
                    break;
                case 'loans':
                    $rows = $pdo->query('SELECT reg_no, semester, amount, date FROM payments WHERE ' . sqlLoanBank())->fetchAll();
                    break;
                case 'enrollments':
                case 'discounts':
                case 'others':
                    $table = $type === 'others' ? 'other_charges' : $type;
                    $rows = $pdo->query("SELECT * FROM `$table`")->fetchAll();
                    break;
                default:
                    throw new Exception('Invalid import type');
            }
            echo json_encode(['status' => 'success', 'rows' => $rows]);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'export_all') {
        requireAdmin();
        try {
            $exportData = [
                'students'    => $pdo->query("SELECT * FROM students ORDER BY id DESC")->fetchAll(),
                'fees'        => $pdo->query("SELECT * FROM fee_structure ORDER BY id DESC")->fetchAll(),
                'enrollments' => $pdo->query("SELECT * FROM enrollments ORDER BY id DESC")->fetchAll(),
                'payments'    => $pdo->query("SELECT * FROM payments ORDER BY id DESC")->fetchAll(),
                'discounts'   => $pdo->query("SELECT * FROM discounts ORDER BY id DESC")->fetchAll(),
                'others'      => $pdo->query("SELECT * FROM other_charges ORDER BY id DESC")->fetchAll(),
                'users'       => $pdo->query("SELECT * FROM users ORDER BY id DESC")->fetchAll(),
                'banks'       => $pdo->query("SELECT * FROM banks ORDER BY id DESC")->fetchAll(),
                'vouchers'    => $pdo->query("SELECT * FROM vouchers ORDER BY id DESC")->fetchAll(),
            ];
            foreach ($exportData['users'] as &$u) {
                $u['permissions'] = json_decode($u['permissions'] ?? '[]');
                unset($u['password']);
            }
            echo json_encode(['status' => 'success', 'data' => $exportData]);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'send_clearance') {
        try {
            $channel = $data['channel'] ?? '';
            $recipient = trim($data['recipient'] ?? '');
            $subject = $data['subject'] ?? 'Fee Clearance Report';

            if (!$recipient) throw new Exception("Recipient is required");

            $settings = $pdo->query("SELECT * FROM settings WHERE id = 1")->fetch();

            $template = !empty($settings['message_template']) ? $settings['message_template'] : DEFAULT_MESSAGE_TEMPLATE;
            $message = strtr($template, [
                '{name}'        => $data['student_name'] ?? '',
                '{reg_no}'      => $data['reg_no'] ?? '',
                '{degree}'      => $data['degree'] ?? '',
                '{batch}'       => $data['batch'] ?? '',
                '{scholarship}' => $data['scholarship'] ?? '',
                '{net_payable}' => $data['net_payable'] ?? '',
                '{from_name}'   => $settings['smtp_from_name'] ?: 'Fee Manager',
            ]);

            $attachment = null;
            if (!empty($data['attachment'])) {
                $raw = $data['attachment'];
                if (strpos($raw, 'base64,') !== false) {
                    $raw = substr($raw, strpos($raw, 'base64,') + 7);
                }
                $decoded = base64_decode($raw, true);
                if ($decoded === false) throw new Exception("Attachment could not be decoded");
                if (strlen($decoded) > 10 * 1024 * 1024) throw new Exception("Attachment is too large (max 10MB)");
                $attachment = [
                    'filename' => $data['attachmentName'] ?? 'attachment.pdf',
                    'mimeType' => 'application/pdf',
                    'content'  => $decoded,
                ];
            }

            if ($channel === 'email') {
                if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception("Recipient must be a valid email address");
                }
                $haveGoogle = !empty($settings['google_service_account_json']) && !empty($settings['google_delegated_user']);
                $haveBrevo = !empty($settings['brevo_api_key']);
                $haveSmtp = !empty($settings['smtp_host']) && !empty($settings['smtp_username']) && !empty($settings['smtp_password']);
                if (!$haveGoogle && !$haveBrevo && !$haveSmtp) {
                    throw new Exception("Email is not configured yet. Ask an admin to set it up under Settings.");
                }
                $fromName = $settings['smtp_from_name'] ?: 'Fee Manager';
                $fromEmail = $settings['smtp_from_email'] ?: $settings['smtp_username'];
                if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception("Sender email is not configured correctly. Ask an admin to fix it under Settings.");
                }

                // Try every configured method in priority order and stop at the first
                // success — a method being configured doesn't guarantee it currently
                // works (e.g. domain-wide delegation not finished yet), so a
                // higher-priority method failing should still fall through to a
                // lower one that might.
                $sent = false;
                $errors = [];

                if (!$sent && $haveGoogle) {
                    try {
                        $accessToken = getGoogleAccessToken($settings['google_service_account_json'], $settings['google_delegated_user']);
                        sendGmailApiEmail($accessToken, $settings['google_delegated_user'], $fromName, $recipient, $subject, $message, $attachment);
                        $sent = true;
                    } catch (\Throwable $e) {
                        $errors[] = "Gmail API: " . $e->getMessage();
                    }
                }

                if (!$sent && $haveBrevo) {
                    try {
                        sendBrevoEmail($settings['brevo_api_key'], $fromEmail, $fromName, $recipient, $subject, $message, $attachment);
                        $sent = true;
                    } catch (\Throwable $e) {
                        $errors[] = "Brevo: " . $e->getMessage();
                    }
                }

                if (!$sent && $haveSmtp) {
                    try {
                        sendSmtpMail(
                            $settings['smtp_host'], $settings['smtp_port'] ?: 587,
                            $settings['smtp_username'], $settings['smtp_password'],
                            $fromEmail, $fromName,
                            $recipient, $subject, $message, $attachment
                        );
                        $sent = true;
                    } catch (\Throwable $smtpError) {
                        // Many hosts block raw outbound SMTP sockets for customer scripts but
                        // still relay PHP's mail() through their own local mail transfer agent —
                        // worth a shot before giving up.
                        try {
                            sendPhpMail($fromEmail, $fromName, $recipient, $subject, $message, $attachment);
                            $sent = true;
                        } catch (\Throwable $mailError) {
                            $errors[] = "SMTP: " . $smtpError->getMessage() . " | mail(): " . $mailError->getMessage();
                        }
                    }
                }

                if (!$sent) {
                    throw new Exception(implode(' — ', $errors));
                }
            } elseif ($channel === 'whatsapp') {
                if (empty($settings['waha_url'])) {
                    throw new Exception("WhatsApp is not configured yet. Ask an admin to set it up under Settings.");
                }
                sendWahaText($settings['waha_url'], $settings['waha_session'], $settings['waha_api_key'], normalizeWahaChatId($recipient), $message);
            } else {
                throw new Exception("Unknown channel: $channel");
            }

            echo json_encode(['status' => 'success']);
        } catch (\Throwable $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    try {
        switch ($action) {
            // --- STUDENTS ---
            case 'save_student':
                // ENFORCE UPPERCASE REG NO
                $reg_no = strtoupper($data['reg_no']);

                // Degree always follows reg_no prefix (legacy index.html correctedStudents logic)
                $degreeFromReg = parseDegreeFromRegNo($reg_no);
                $degree = $degreeFromReg !== '' ? $degreeFromReg : ($data['degree'] ?? '');

                $mobile = $data['mobile'] ?? '';
                $email = $data['email'] ?? '';

                // Safely handle empty total_package amounts
                $total_package = (isset($data['total_package']) && $data['total_package'] !== '') ? $data['total_package'] : null;

                $columns = ['reg_no', 'name', 'degree', 'batch', 'mobile', 'email', 'total_package'];
                $values = [$reg_no, $data['name'], $degree, $data['batch'], $mobile, $email, $total_package];
                $updateCols = ['name=?', 'degree=?', 'batch=?', 'mobile=?', 'email=?', 'total_package=?'];
                $updateValues = [$data['name'], $degree, $data['batch'], $mobile, $email, $total_package];

                // reference comes from an ensureColumn() auto-migration that can
                // silently fail — only reference it once columnExists() confirms
                // it's actually there, or this save would hard-fail with "Unknown
                // column" instead of just skipping the field until it exists.
                if (columnExists($pdo, 'students', 'reference')) {
                    $reference = $data['reference'] ?? '';
                    $columns[] = 'reference';
                    $values[] = $reference;
                    $updateCols[] = 'reference=?';
                    $updateValues[] = $reference;
                }

                $colList = '`' . implode('`, `', $columns) . '`';
                $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                $stmt = $pdo->prepare("INSERT INTO students ($colList) VALUES ($placeholders)
                                       ON DUPLICATE KEY UPDATE " . implode(', ', $updateCols));
                $stmt->execute(array_merge($values, $updateValues));
                break;

            case 'delete_student':
            case 'delete_students':
                // The frontend sometimes sends reg_no instead of id
                $delId = $data['reg_no'] ?? $id; 
                $stmt = $pdo->prepare("DELETE FROM students WHERE reg_no = ? OR id = ?");
                $stmt->execute([$delId, $delId]);
                break;

            // --- FEE STRUCTURE ---
            case 'save_fee':
                $sql = "INSERT INTO fee_structure (id, degree, batch, per_cr_fee, per_course_fee, reg_fee, other_fee) 
                        VALUES (?, ?, ?, ?, ?, ?, ?) 
                        ON DUPLICATE KEY UPDATE degree=?, batch=?, per_cr_fee=?, per_course_fee=?, reg_fee=?, other_fee=?";
                $dbId = (is_numeric($id) && $id > 0) ? $id : null;
                
                $per_cr_fee = empty($data['per_cr_fee']) ? 0 : $data['per_cr_fee'];
                $per_course_fee = empty($data['per_course_fee']) ? 0 : $data['per_course_fee'];
                $reg_fee = empty($data['reg_fee']) ? 0 : $data['reg_fee'];
                $other_fee = empty($data['other_fee']) ? 0 : $data['other_fee'];

                $stmt = $pdo->prepare($sql);
                $stmt->execute([$dbId, $data['degree'], $data['batch'], $per_cr_fee, $per_course_fee, $reg_fee, $other_fee,
                                $data['degree'], $data['batch'], $per_cr_fee, $per_course_fee, $reg_fee, $other_fee]);
                break;
            
            case 'delete_fee':
            case 'delete_fees':
                $stmt = $pdo->prepare("DELETE FROM fee_structure WHERE id = ?");
                $stmt->execute([$id]);
                break;

            // --- ENROLLMENTS ---
            case 'save_enrollment':
                $dbId = (is_numeric($id) && $id > 0) ? $id : null;
                $cr = empty($data['cr']) ? 0 : $data['cr'];
                $courses = empty($data['courses']) ? 0 : $data['courses'];
                $reg_no = strtoupper($data['reg_no']);

                $stmt = $pdo->prepare("INSERT INTO enrollments (id, reg_no, name, semester, cr, courses) VALUES (?, ?, ?, ?, ?, ?)
                                       ON DUPLICATE KEY UPDATE reg_no=?, name=?, semester=?, cr=?, courses=?");
                $stmt->execute([$dbId, $reg_no, $data['name'], $data['semester'], $cr, $courses,
                                $reg_no, $data['name'], $data['semester'], $cr, $courses]);
                break;
            
            case 'delete_enrollment':
            case 'delete_enrollments':
                $stmt = $pdo->prepare("DELETE FROM enrollments WHERE id = ?");
                $stmt->execute([$id]);
                break;

            // --- PAYMENTS ---
            case 'save_payment':
                $dbId = (is_numeric($id) && $id > 0) ? $id : null;
                $formattedDate = formatDateForDB($data['date'] ?? '');
                $amount = empty($data['amount']) ? 0 : $data['amount'];
                $reg_no = strtoupper($data['reg_no']);
                $bank = $data['bank'] ?? '';

                $stmt = $pdo->prepare("INSERT INTO payments (id, reg_no, name, semester, amount, date, bank) VALUES (?, ?, ?, ?, ?, ?, ?)
                                       ON DUPLICATE KEY UPDATE reg_no=?, name=?, semester=?, amount=?, date=?, bank=?");
                $stmt->execute([$dbId, $reg_no, $data['name'], $data['semester'], $amount, $formattedDate, $bank,
                                $reg_no, $data['name'], $data['semester'], $amount, $formattedDate, $bank]);
                break;
            
            case 'delete_payment':
            case 'delete_payments':
                $stmt = $pdo->prepare("DELETE FROM payments WHERE id = ?");
                $stmt->execute([$id]);
                break;

            // --- DISCOUNTS ---
            case 'save_discount':
                $dbId = (is_numeric($id) && $id > 0) ? $id : null;
                $rawDiscount = $data['discount'] ?? 0;
                $discount = floatval(str_replace('%', '', $rawDiscount));
                $reg_no = strtoupper($data['reg_no']);

                $columns = ['id', 'reg_no', 'name', 'term', 'discount'];
                $values = [$dbId, $reg_no, $data['name'], $data['term'], $discount];
                $updateCols = ['reg_no=?', 'name=?', 'term=?', 'discount=?'];
                $updateValues = [$reg_no, $data['name'], $data['term'], $discount];

                // Each of these columns comes from an ensureColumn() auto-migration that
                // can silently fail (e.g. no ALTER privilege on this DB user) — never
                // reference one that columnExists() hasn't confirmed is actually there,
                // or this save would hard-fail with "Unknown column" instead of just
                // skipping the field that isn't available yet.
                if (columnExists($pdo, 'discounts', 'description')) {
                    $description = $data['description'] ?? '';
                    $columns[] = 'description';
                    $values[] = $description;
                    $updateCols[] = 'description=?';
                    $updateValues[] = $description;
                }

                $hasAttachmentCols = columnExists($pdo, 'discounts', 'attachment_name')
                    && columnExists($pdo, 'discounts', 'attachment_type')
                    && columnExists($pdo, 'discounts', 'attachment_data');

                // Only touch the attachment columns when the frontend actually sent a
                // new file or an explicit removal — otherwise an edit that doesn't
                // touch the attachment must leave whatever's already stored alone.
                if ($hasAttachmentCols && !empty($data['removeAttachment'])) {
                    $columns = array_merge($columns, ['attachment_name', 'attachment_type', 'attachment_data']);
                    $values = array_merge($values, [null, null, null]);
                    $updateCols = array_merge($updateCols, ['attachment_name=?', 'attachment_type=?', 'attachment_data=?']);
                    $updateValues = array_merge($updateValues, [null, null, null]);
                } elseif ($hasAttachmentCols && !empty($data['attachment'])) {
                    [$mimeType, $base64] = parseDataUrlUpload(
                        $data['attachment'],
                        ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'],
                        5 * 1024 * 1024
                    );
                    $attachmentName = $data['attachmentName'] ?? 'attachment';
                    $columns = array_merge($columns, ['attachment_name', 'attachment_type', 'attachment_data']);
                    $values = array_merge($values, [$attachmentName, $mimeType, $base64]);
                    $updateCols = array_merge($updateCols, ['attachment_name=?', 'attachment_type=?', 'attachment_data=?']);
                    $updateValues = array_merge($updateValues, [$attachmentName, $mimeType, $base64]);
                }

                $colList = '`' . implode('`, `', $columns) . '`';
                $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                $stmt = $pdo->prepare("INSERT INTO discounts ($colList) VALUES ($placeholders)
                                       ON DUPLICATE KEY UPDATE " . implode(', ', $updateCols));
                $stmt->execute(array_merge($values, $updateValues));
                break;

            case 'delete_discount':
            case 'delete_discounts':
                $stmt = $pdo->prepare("DELETE FROM discounts WHERE id = ?");
                $stmt->execute([$id]);
                break;

            // --- OTHER CHARGES ---
            case 'save_other':
                $dbId = (is_numeric($id) && $id > 0) ? $id : null;
                $amount = empty($data['amount']) ? 0 : $data['amount'];
                $reg_no = strtoupper($data['reg_no'] ?? '');
                $data['name'] = $data['name'] ?? '';

                $stmt = $pdo->prepare("INSERT INTO other_charges (id, reg_no, name, semester, fee_name, amount) VALUES (?, ?, ?, ?, ?, ?)
                                       ON DUPLICATE KEY UPDATE reg_no=?, name=?, semester=?, fee_name=?, amount=?");
                $stmt->execute([$dbId, $reg_no, $data['name'], $data['semester'], $data['fee_name'], $amount,
                                $reg_no, $data['name'], $data['semester'], $data['fee_name'], $amount]);
                break;
            
            case 'delete_other':
            case 'delete_others':
                $stmt = $pdo->prepare("DELETE FROM other_charges WHERE id = ?");
                $stmt->execute([$id]);
                break;

            // --- BANKS ---
            case 'save_bank':
                $dbId = (is_numeric($id) && $id > 0) ? $id : null;

                $columns = ['id', 'name', 'account_no'];
                $values = [$dbId, $data['name'], $data['account_no']];
                $updateCols = ['name=?', 'account_no=?'];
                $updateValues = [$data['name'], $data['account_no']];

                // branch/branch_code come from an ensureColumn() auto-migration that can
                // silently fail — only reference them once columnExists() confirms they're
                // actually there, or this save would hard-fail with "Unknown column"
                // instead of just skipping the field until it exists.
                if (columnExists($pdo, 'banks', 'branch')) {
                    $branch = $data['branch'] ?? '';
                    $columns[] = 'branch';
                    $values[] = $branch;
                    $updateCols[] = 'branch=?';
                    $updateValues[] = $branch;
                }
                if (columnExists($pdo, 'banks', 'branch_code')) {
                    $branchCode = $data['branch_code'] ?? '';
                    $columns[] = 'branch_code';
                    $values[] = $branchCode;
                    $updateCols[] = 'branch_code=?';
                    $updateValues[] = $branchCode;
                }

                $colList = '`' . implode('`, `', $columns) . '`';
                $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                $stmt = $pdo->prepare("INSERT INTO banks ($colList) VALUES ($placeholders)
                                       ON DUPLICATE KEY UPDATE " . implode(', ', $updateCols));
                $stmt->execute(array_merge($values, $updateValues));
                break;

            case 'delete_bank':
            case 'delete_banks':
                 $stmt = $pdo->prepare("DELETE FROM banks WHERE id = ?");
                 $stmt->execute([$id]);
                 break;

            // --- VOUCHERS ---
            case 'save_voucher':
                $dbId = (is_numeric($id) && $id > 0) ? $id : null;
                $challanNo = trim($data['challan_no'] ?? '');
                if ($challanNo === '') throw new Exception("Challan No is required");
                $reg_no = strtoupper($data['reg_no'] ?? '');
                $amount = empty($data['amount']) ? 0 : $data['amount'];
                $voucherDate = formatDateForDB($data['date'] ?? '');
                $dueDate = formatDateForDB($data['due_date'] ?? '');

                $columns = ['id', 'challan_no', 'reg_no', 'name', 'program', 'sem', 'particulars', 'amount', 'bank', 'bank_account_no', 'bank_branch', 'bank_branch_code', 'date', 'due_date'];
                $values = [$dbId, $challanNo, $reg_no, $data['name'] ?? '', $data['program'] ?? '', $data['sem'] ?? '',
                    $data['particulars'] ?? '', $amount, $data['bank'] ?? '', $data['bank_account_no'] ?? '',
                    $data['bank_branch'] ?? '', $data['bank_branch_code'] ?? '', $voucherDate, $dueDate];
                $updateCols = ['challan_no=?', 'reg_no=?', 'name=?', 'program=?', 'sem=?', 'particulars=?', 'amount=?', 'bank=?', 'bank_account_no=?', 'bank_branch=?', 'bank_branch_code=?', 'date=?', 'due_date=?'];
                $updateValues = [$challanNo, $reg_no, $data['name'] ?? '', $data['program'] ?? '', $data['sem'] ?? '',
                    $data['particulars'] ?? '', $amount, $data['bank'] ?? '', $data['bank_account_no'] ?? '',
                    $data['bank_branch'] ?? '', $data['bank_branch_code'] ?? '', $voucherDate, $dueDate];

                // Record who created the voucher — only on first creation, and
                // left out of the UPDATE clause entirely so a later edit (by
                // this user or another) never overwrites the original creator.
                if (columnExists($pdo, 'vouchers', 'created_by') && !$dbId) {
                    $columns[] = 'created_by';
                    $values[] = $_SESSION['user']['username'] ?? '';
                }

                $colList = '`' . implode('`, `', $columns) . '`';
                $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                $stmt = $pdo->prepare("INSERT INTO vouchers ($colList) VALUES ($placeholders)
                    ON DUPLICATE KEY UPDATE " . implode(', ', $updateCols));
                $stmt->execute(array_merge($values, $updateValues));
                break;

            case 'delete_voucher':
            case 'delete_vouchers':
                requireAdmin();
                $stmt = $pdo->prepare("DELETE FROM vouchers WHERE id = ?");
                $stmt->execute([$id]);
                break;

            // --- VOUCHER PARTICULARS (settings list: name + auto-number prefix) ---
            case 'save_particular':
                requireAdmin();
                $dbId = (is_numeric($id) && $id > 0) ? $id : null;
                $name = trim($data['name'] ?? '');
                if ($name === '') throw new Exception("Name is required");
                $prefix = trim($data['prefix'] ?? '');
                $stmt = $pdo->prepare("INSERT INTO voucher_particulars (id, name, prefix) VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE name=?, prefix=?");
                $stmt->execute([$dbId, $name, $prefix, $name, $prefix]);
                break;

            case 'delete_particular':
            case 'delete_particulars':
                requireAdmin();
                $stmt = $pdo->prepare("DELETE FROM voucher_particulars WHERE id = ?");
                $stmt->execute([$id]);
                break;

            // --- USERS ---
            case 'save_user':
                requireAdmin();
                $dbId = (is_numeric($id) && $id > 0) ? $id : null;
                $perms = json_encode($data['permissions'] ?? []);

                if (!empty($data['password'])) {
                    $hashedPassword = password_hash($data['password'], PASSWORD_DEFAULT);
                    if ($dbId) {
                        $stmt = $pdo->prepare("UPDATE users SET username=?, password=?, role=?, permissions=? WHERE id=?");
                        $stmt->execute([$data['username'], $hashedPassword, $data['role'], $perms, $dbId]);
                    } else {
                        $stmt = $pdo->prepare("INSERT INTO users (username, password, role, permissions) VALUES (?, ?, ?, ?)");
                        $stmt->execute([$data['username'], $hashedPassword, $data['role'], $perms]);
                    }
                } else {
                    if (!$dbId) throw new Exception("Password is required for new users");
                    $stmt = $pdo->prepare("UPDATE users SET username=?, role=?, permissions=? WHERE id=?");
                    $stmt->execute([$data['username'], $data['role'], $perms, $dbId]);
                }
                break;
            
            case 'delete_user':
            case 'delete_users':
                requireAdmin();
                $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
                $stmt->execute([$id]);
                break;

            // --- BULK OPERATIONS ---
            case 'delete_all':
                requireAdmin();
                $table = $input['table'];
                $map = ['fees' => 'fee_structure', 'others' => 'other_charges'];
                if(isset($map[$table])) $table = $map[$table];

                if ($table === 'loans') {
                    // "loans" isn't a real table — it's payments tagged bank = 'Loan'
                    $pdo->exec('DELETE FROM payments WHERE ' . sqlLoanBank());
                } elseif ($table === 'payments') {
                    // Never let a Payments-tab bulk delete touch loan-sourced rows
                    $pdo->exec('DELETE FROM payments WHERE ' . sqlNotLoanBank());
                } else {
                    $allowed = ['students', 'fee_structure', 'enrollments', 'discounts', 'other_charges', 'users', 'banks', 'vouchers'];
                    if (in_array($table, $allowed)) {
                        $pdo->query("TRUNCATE TABLE $table");
                    }
                }
                break;

            case 'delete_semester':
                 $table = $input['table'];
                 $term = $input['term'];
                 $map = ['others' => 'other_charges'];
                 if(isset($map[$table])) $table = $map[$table];

                 if (!$term) break;

                 if ($table === 'loans') {
                     $stmt = $pdo->prepare('DELETE FROM payments WHERE ' . sqlLoanBank() . ' AND semester LIKE ?');
                     $stmt->execute(["%$term%"]);
                 } elseif ($table === 'payments') {
                     $stmt = $pdo->prepare('DELETE FROM payments WHERE ' . sqlNotLoanBank() . ' AND semester LIKE ?');
                     $stmt->execute(["%$term%"]);
                 } elseif (in_array($table, ['enrollments', 'other_charges'])) {
                     $stmt = $pdo->prepare("DELETE FROM $table WHERE semester LIKE ?");
                     $stmt->execute(["%$term%"]);
                 }
                 break;

            default:
                throw new Exception("Invalid Action: $action");
        }
        echo json_encode(['status' => 'success']);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
}
?>
