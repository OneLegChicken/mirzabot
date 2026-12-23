<?php
$owner = $_SESSION['panel_owner'];
$factor = panelFactor($pdo, $owner);
if (($_SESSION['setup']['expires'] ?? 0) <= time()) unset($_SESSION['setup']);

function panelSecurityRedirect(): never
{
    header('Location: settings.php?tab=security');
    exit;
}

function panelSignOutAll(PDO $pdo, string $owner): never
{
    db_query($pdo, 'DELETE FROM panel_sessions WHERE owner_id=?', [$owner]);
    panelEnd();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (in_array($action, ['revoke', 'others', 'start', 'enable', 'disable', 'cancel'], true)) {
        csrf_check_post();
        if ($action === 'others') {
            db_query($pdo, 'DELETE FROM panel_sessions WHERE owner_id=? AND sid<>?', [$owner, panelSid()]);
            panelAudit('session.revoke_others');
            panelSecurityRedirect();
        }
        if ($action === 'revoke') {
            $sid = $_POST['sid'] ?? '';
            if (is_string($sid) && $sid !== panelSid() && preg_match('/^[a-f0-9]{64}$/D', $sid)) {
                $removed = db_query($pdo, 'DELETE FROM panel_sessions WHERE owner_id=? AND sid=?', [$owner, $sid]);
                panelAudit('session.revoke', $removed->rowCount() ? 'success' : 'missing');
            }
            panelSecurityRedirect();
        }
        if ($action === 'cancel') {
            unset($_SESSION['setup']);
            panelSecurityRedirect();
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $password = $_POST['current_password'] ?? null;
        $admin = db_fetch($pdo, 'SELECT password FROM admin WHERE id_admin=?', [$owner]);
        if (is_string($password) && check_login_rate($ip) && password_verify($password, $admin['password'])) {
            if ($action === 'start' && !$factor) {
                $_SESSION['setup'] = ['raw' => random_bytes(20), 'recovery' => bin2hex(random_bytes(16)),
                    'expires' => time() + 600];
                panelSecurityRedirect();
            }
            if ($action === 'enable' && !$factor && isset($_SESSION['setup']) && ($_POST['saved'] ?? '') === '1') {
                $setup = $_SESSION['setup'];
                $step = panelStep($setup['raw'], panelCode());
                if ($step !== null) {
                    db_query($pdo, 'INSERT INTO panel_factors (owner_id, sealed, recovery, last_step) VALUES (?, ?, ?, ?)',
                        [$owner, panelSeal($owner, $setup['raw']), hash('sha256', $setup['recovery']), $step]);
                    panelAudit('2fa.enable');
                    panelSignOutAll($pdo, $owner);
                }
            }
            if ($action === 'disable' && $factor && panelVerify($pdo, $factor, panelCode(), false)) {
                db_query($pdo, 'DELETE FROM panel_factors WHERE owner_id=? AND recovery=?', [$owner, $factor['recovery']]);
                panelAudit('2fa.disable');
                panelSignOutAll($pdo, $owner);
            }
        }
        panelAudit('2fa.' . $action, 'denied');
        flash('error', $securityText['failed']);
        panelSecurityRedirect();
    }
}
