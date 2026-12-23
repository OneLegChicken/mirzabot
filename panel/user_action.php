<?php
require_once __DIR__ . '/inc/config.php';
require_auth('moderate');
require_once __DIR__ . '/inc/workspace.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
csrf_check_post();
$action = $_POST['action'] ?? '';
$id = (int) ($_POST['id'] ?? 0);
$back = directoryUrl(directoryState($_POST), ($_POST['back'] ?? '') === 'profile' ? $id : null);

if (!$id) {
    flash('error', $textbotlang['panel']['userActionInvalidUserId']);
    header('Location: users.php'); exit;
}

$user = db_fetch($pdo, "SELECT id, User_Status FROM user WHERE id = ?", [$id]);
if (!$user) {
    flash('error', $textbotlang['panel']['userActionUserNotFound']);
    header('Location: users.php'); exit;
}

switch ($action) {
    case 'block':
        if ($user['User_Status'] === 'block') {
            flash('warning', $textbotlang['panel']['userActionUserAlreadyBlocked']);
        } else {
            db_query($pdo, 'UPDATE user SET User_Status=? WHERE id=?', ['block', $id]);
            flash('success', sprintf($textbotlang['panel']['userActionUserBlockedSuccess'], $id));
            panelAudit('customer.' . $action, 'success', (string) $id);
        }
        break;

    case 'unblock':
        if ($user['User_Status'] !== 'block') {
            flash('warning', $textbotlang['panel']['userActionUserIsActive']);
        } else {
            db_query($pdo, 'UPDATE user SET User_Status=? WHERE id=?', ['active', $id]);
            flash('success', sprintf($textbotlang['panel']['userActionUserUnblockedSuccess'], $id));
            panelAudit('customer.' . $action, 'success', (string) $id);
        }
        break;

    default:
        flash('error', $textbotlang['panel']['userActionInvalidOperation']);
}

header("Location: $back"); exit;
