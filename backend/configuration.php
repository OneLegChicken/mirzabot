<?php

function config_all(string $scope, bool $fresh = false): array
{
    global $pdo;
    static $cache = [];
    if ($fresh || !isset($cache[$scope])) {
        try {
            $stmt = $pdo->prepare("SELECT name, value FROM config WHERE scope = ?");
            $stmt->execute([$scope]);
            $cache[$scope] = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            error_log("Query failed: " . $e->getMessage());
            return [];
        }
    }
    return $cache[$scope];
}

function config_get(string $scope, string $name, $default = null)
{
    $all = config_all($scope);
    return array_key_exists($name, $all) ? $all[$name] : $default;
}

function config_set(string $scope, string $name, $value): void
{
    global $pdo;
    if (is_array($value)) {
        $value = json_encode($value, JSON_UNESCAPED_UNICODE);
    }
    $value = $value === null ? null : (string) $value;
    $pdo->prepare("INSERT INTO config (scope, name, value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")->execute([$scope, $name, $value]);
    config_all($scope, true);
}
