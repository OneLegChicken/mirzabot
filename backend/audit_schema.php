<?php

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
