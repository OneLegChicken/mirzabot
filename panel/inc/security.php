<?php
// The schema is also used by the isolated SQLite panel test.
const PANEL_IDLE = 1800;
const PANEL_LIFETIME = 43200;

function panelSchema(PDO $pdo): void
{
    static $ready = false;
    if ($ready) return;
    try {
        $pdo->query('SELECT sid FROM panel_sessions WHERE 1=0');
        $pdo->query('SELECT owner_id FROM panel_factors WHERE 1=0');
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', 'HY000'], true)) throw $e;
        $pdo->exec('CREATE TABLE IF NOT EXISTS panel_sessions (
            sid CHAR(64) PRIMARY KEY, owner_id VARCHAR(500) NOT NULL,
            issued BIGINT NOT NULL, seen BIGINT NOT NULL, address VARCHAR(45) NOT NULL
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS panel_factors (
            owner_id VARCHAR(500) PRIMARY KEY, sealed VARCHAR(128) NOT NULL,
            recovery CHAR(64) NOT NULL, last_step BIGINT NOT NULL
        )');
    }
    $ready = true;
}

function panelFactor(PDO $pdo, string $owner): ?array
{
    return db_fetch($pdo, 'SELECT * FROM panel_factors WHERE owner_id = ?', [$owner]);
}

function panelCredential(array $admin, ?array $factor): string
{
    return hash('sha256', $admin['password'] . "\0" . ($factor['sealed'] ?? ''));
}

function panelSid(): string
{
    return hash('sha256', session_id());
}

function panelStart(PDO $pdo, array $admin, ?array $factor): void
{
    $owner = (string) $admin['id_admin'];
    $now = time();
    db_query($pdo, 'DELETE FROM panel_sessions WHERE seen <= ? OR issued <= ?',
        [$now - PANEL_IDLE, $now - PANEL_LIFETIME]);
    if (!session_regenerate_id(true)) {
        http_response_code(503);
        exit;
    }
    $_SESSION = [];
    db_query($pdo, 'INSERT INTO panel_sessions (sid, owner_id, issued, seen, address) VALUES (?, ?, ?, ?, ?)',
        [panelSid(), $owner, $now, $now, $_SERVER['REMOTE_ADDR'] ?? '']);
    $_SESSION = ['admin_user' => $admin['username'], 'panel_owner' => $owner,
        'panel_credential' => panelCredential($admin, $factor), 'login_time' => $now];
}

function panelEnd(): never
{
    $_SESSION = [];
    $params = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => 1, 'path' => $params['path'],
        'domain' => $params['domain'], 'secure' => $params['secure'], 'httponly' => true, 'samesite' => 'Lax']);
    session_destroy();
    header('Location: login.php');
    exit;
}

// Generate exactly 160 bits, so manual Base32 setup never needs padding.
function panelBase32(string $raw): string
{
    $bits = '';
    foreach (unpack('C*', $raw) as $byte) $bits .= sprintf('%08b', $byte);
    $encoded = '';
    foreach (str_split($bits, 5) as $chunk) $encoded .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[bindec($chunk)];
    return $encoded;
}

// RFC 6238, default authenticator profile (SHA-1, six digits, 30 seconds).
function panelOtp(string $secret, int $step): string
{
    $mac = hash_hmac('sha1', pack('J', $step), $secret, true);
    $offset = ord($mac[19]) & 15;
    $value = unpack('N', substr($mac, $offset, 4))[1] & 0x7fffffff;
    return sprintf('%06d', $value % 1000000);
}

function panelStep(string $secret, string $code): ?int
{
    if (!preg_match('/^[0-9]{6}$/D', $code)) return null;
    $now = intdiv(time(), 30);
    foreach ([$now, $now - 1, $now + 1] as $step) {
        if (hash_equals(panelOtp($secret, $step), $code)) return $step;
    }
    return null;
}

function panelKey(string $owner): string
{
    global $APIKEY;
    $key = getenv('MIRZA_PANEL_2FA_KEY') ?: ($APIKEY ?? '');
    if (strlen($key) < 32) throw new RuntimeException('Panel encryption key unavailable');
    return hash_hkdf('sha256', $key, 32, 'panel-totp-v1:' . $owner);
}

function panelSeal(string $owner, string $raw): string
{
    $iv = random_bytes(12);
    $cipher = openssl_encrypt($raw, 'aes-256-gcm', panelKey($owner), OPENSSL_RAW_DATA, $iv, $tag, $owner);
    if ($cipher === false) throw new RuntimeException('Could not protect authenticator');
    return base64_encode($iv . $tag . $cipher);
}

function panelCode(): string
{
    return is_string($_POST['code'] ?? null) ? trim($_POST['code']) : '';
}

// Recovery is accepted only with a verified login password. It resets the factor
// and revokes existing sessions. Both paths consume the credential atomically.
function panelVerify(PDO $pdo, ?array &$factor, string $code, bool $allowRecovery): bool
{
    if (!$factor) return true;
    $id = $factor['owner_id'];
    if ($allowRecovery && hash_equals($factor['recovery'], hash('sha256', $code))) {
        $pdo->beginTransaction();
        try {
            $count = db_query($pdo, 'DELETE FROM panel_factors WHERE owner_id=? AND recovery=?',
                [$id, $factor['recovery']])->rowCount();
            if ($count === 1) db_query($pdo, 'DELETE FROM panel_sessions WHERE owner_id=?', [$id]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        if ($count !== 1) return false;
        $factor = null;
        return true;
    }
    $data = base64_decode($factor['sealed'], true);
    if ($data === false || strlen($data) !== 48) return false;
    $raw = openssl_decrypt(substr($data, 28), 'aes-256-gcm', panelKey($id), OPENSSL_RAW_DATA,
        substr($data, 0, 12), substr($data, 12, 16), $id);
    if ($raw === false || ($step = panelStep($raw, $code)) === null) return false;
    return db_query($pdo, 'UPDATE panel_factors SET last_step=? WHERE owner_id=? AND recovery=? AND last_step < ?',
        [$step, $id, $factor['recovery'], $step])->rowCount() === 1;
}
