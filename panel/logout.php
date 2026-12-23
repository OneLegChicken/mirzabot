<?php
require_once __DIR__ . '/inc/config.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
require_auth('self');
csrf_check_post();
db_query($pdo, 'DELETE FROM panel_sessions WHERE sid=? AND owner_id=?', [panelSid(), $_SESSION['panel_owner']]);
panelAudit('logout');
panelEnd();
