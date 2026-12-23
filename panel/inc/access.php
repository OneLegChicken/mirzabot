<?php
// Only the configured bot owner can delegate these web-panel capabilities.
const PANEL_GRANTS = ['records', 'moderate', 'credit', 'groups', 'catalog', 'content'];

function panelAccessSchema(PDO $pdo): void
{
    static $ready = false;
    if ($ready) return;
    try {
        $pdo->query('SELECT event_id FROM panel_audit WHERE 1=0');
        $pdo->query('SELECT admin_id FROM panel_permissions WHERE 1=0');
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', 'HY000'], true)) throw $e;
        $sequence = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT PRIMARY KEY AUTO_INCREMENT';
        $pdo->exec("CREATE TABLE IF NOT EXISTS panel_audit (
            event_id $sequence, occurred BIGINT NOT NULL, actor VARCHAR(500) NOT NULL,
            event_name VARCHAR(80) NOT NULL, outcome VARCHAR(16) NOT NULL,
            subject VARCHAR(500) NOT NULL, detail VARCHAR(255) NOT NULL, address VARCHAR(45) NOT NULL
        )");
        $pdo->exec('CREATE TABLE IF NOT EXISTS panel_permissions (
            admin_id VARCHAR(500) PRIMARY KEY, capabilities VARCHAR(255) NOT NULL
        )');
    }
    $ready = true;
}

// Only pass controlled event names, IDs and allowlisted metadata. Never log request bodies.
function panelAudit(string $event, string $outcome = 'success', string $subject = '',
                    string $detail = '', ?string $actor = null): void
{
    global $pdo;
    panelAccessSchema($pdo);
    $address = $_SERVER['REMOTE_ADDR'] ?? '';
    db_query($pdo, 'INSERT INTO panel_audit (occurred, actor, event_name, outcome, subject, detail, address)
        VALUES (?, ?, ?, ?, ?, ?, ?)', [time(), $actor ?? $_SESSION['panel_owner'] ?? '', $event, $outcome,
        $subject, $detail, filter_var($address, FILTER_VALIDATE_IP) ? $address : '']);
}

function panelOwner(): bool
{
    global $adminnumber;
    $configured = trim((string) ($adminnumber ?? ''));
    return $configured !== '' && $configured === ($_SESSION['panel_owner'] ?? null);
}

function panelGrants(string $id): array
{
    global $pdo;
    $row = db_fetch($pdo, 'SELECT capabilities FROM panel_permissions WHERE admin_id=?', [$id]);
    return array_values(array_intersect(PANEL_GRANTS, explode(',', $row['capabilities'] ?? '')));
}

function panelCan(string $key): bool
{
    if (!isset($_SESSION['panel_owner'])) return false;
    if ($key === 'self' || panelOwner()) return true;
    static $grants = null;
    $grants ??= panelGrants($_SESSION['panel_owner']);
    return in_array($key, $grants, true);
}

function panelRequire(string $key): void
{
    global $accessText;
    if (panelCan($key)) return;
    panelAudit('access.' . $key, 'denied');
    http_response_code(403);
    exit($accessText['denied']);
}

function panelHome(): string
{
    if (panelCan('records')) return 'index.php';
    if (panelCan('catalog')) return 'product.php';
    if (panelCan('content')) return 'bottext.php';
    return 'settings.php?tab=security';
}

function panelSavePermissions(): never
{
    global $pdo, $factor, $accessText, $securityText;
    panelRequire('owner');
    csrf_check_post();
    $target = $_POST['admin_id'] ?? '';
    $requested = $_POST['grants'] ?? [];
    if (!is_string($target) || $target === '' || strlen($target) > 500
        || !is_array($requested) || count($requested) !== count(array_filter($requested, 'is_string'))
        || array_diff($requested, PANEL_GRANTS)) {
        http_response_code(400);
        exit;
    }
    $grants = array_values(array_intersect(PANEL_GRANTS, $requested));
    if (array_intersect(['credit', 'groups', 'moderate'], $grants) && !in_array('records', $grants, true)) {
        flash('error', $accessText['requires']);
        header('Location: settings.php?tab=permissions');
        exit;
    }
    $password = $_POST['current_password'] ?? null;
    $admin = db_fetch($pdo, 'SELECT password FROM admin WHERE id_admin=?', [$_SESSION['panel_owner']]);
    if (!is_string($password) || !check_login_rate($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0')
        || !password_verify($password, $admin['password']) || !panelVerify($pdo, $factor, panelCode(), false)) {
        panelAudit('permissions.change', 'denied');
        flash('error', $securityText['failed']);
        header('Location: settings.php?tab=permissions');
        exit;
    }
    $pdo->beginTransaction();
    try {
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $recipient = db_fetch($pdo, 'SELECT id_admin, rule FROM admin WHERE id_admin=?' . $lock, [$target]);
        if (!$recipient || $recipient['rule'] !== 'administrator' || (string) $recipient['id_admin'] !== $target
            || $target === $_SESSION['panel_owner']) {
            $pdo->rollBack();
            panelAudit('permissions.change', 'denied');
            http_response_code(403);
            exit($accessText['denied']);
        }
        $old = panelGrants($target);
        db_query($pdo, 'DELETE FROM panel_permissions WHERE admin_id=?', [$target]);
        if ($grants) {
            db_query($pdo, 'INSERT INTO panel_permissions (admin_id, capabilities) VALUES (?,?)',
                [$target, implode(',', $grants)]);
        }
        db_query($pdo, 'DELETE FROM panel_sessions WHERE owner_id=?', [$target]);
        panelAudit('permissions.change', 'success', $target,
            (implode(',', $old) ?: '-') . ' → ' . (implode(',', $grants) ?: '-'));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    clear_login_rate($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    flash('success', $accessText['saved']);
    header('Location: settings.php?tab=permissions');
    exit;
}

// The bot can run before the optional panel tables have been initialized.
function panelRemoveAdmin(PDO $db, string $id, string $actor): bool
{
    global $adminnumber;
    if ($id === '' || $id === trim((string) $adminnumber)) return false;
    $db->beginTransaction();
    try {
        $removed = db_query($db, 'DELETE FROM admin WHERE TRIM(id_admin)=?', [$id])->rowCount();
        if ($removed) {
            $commands = [
                ['DELETE FROM panel_permissions WHERE admin_id=?', [$id]],
                ['DELETE FROM panel_sessions WHERE owner_id=?', [$id]],
                ['DELETE FROM panel_factors WHERE owner_id=?', [$id]],
                ["INSERT INTO panel_audit (occurred, actor, event_name, outcome, subject, detail, address)
                    VALUES (?, ?, 'admin.remove', 'success', ?, 'Telegram', '')", [time(), $actor, $id]],
            ];
            foreach ($commands as [$sql, $args]) {
                try {
                    db_query($db, $sql, $args);
                } catch (PDOException $e) {
                    if ($e->getCode() !== '42S02' && !str_contains($e->getMessage(), 'no such table')) throw $e;
                }
            }
        }
        $db->commit();
        return $removed > 0;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
