<?php
ini_set('error_log', 'error_log');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/panels/bootstrap.php';

require_once __DIR__ . '/panels/PanelAccounts.php';
require_once __DIR__ . '/panels/PanelRenewals.php';

class ManagePanel
{
    public $pdo, $domainhosts, $name_panel;

    use PanelAccounts;
    use PanelRenewals;
}
