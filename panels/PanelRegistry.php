<?php

class PanelRegistry
{
    private static $types = [
        'marzban' => 'Marzban',
        'marzneshin' => 'Marzneshin',
        'x-ui_single' => 'XuiSingle',
        'hiddify' => 'Hiddify',
        'Manualsale' => 'Manualsale',
        'WGDashboard' => 'WGDashboard',
        'ibsng' => 'Ibsng',
        'mikrotik' => 'Mikrotik',
        'mirza_agent' => 'MirzaAgent',
        'rebecca' => 'Rebeca',
        'nexora' => 'Nexora',
        'wg_mate' => 'WGMate',
        'nodex' => 'NodeX',
        'guard' => 'NodeX',
        // Keep existing installations that stored the previous panel key working.
        'solidlayer' => 'NodeX',
        'ovira' => 'Ovira',
    ];

    private static $instances = [];

    public static function supportsExtraVolume(string $type, ManagePanel $manager): bool
    {
        $driver = self::driver($type, $manager);
        return $driver !== null
            && (new ReflectionMethod($driver, 'extraVolume'))->getDeclaringClass()->getName() !== BasePanelDriver::class;
    }

    public static function driver($type, ManagePanel $manager)
    {
        $type = (string) $type;
        if (!isset(self::$types[$type])) {
            return null;
        }
        if (!isset(self::$instances[$type])) {
            $class = self::$types[$type] . 'PanelDriver';
            if (!class_exists($class, false)) {
                require_once __DIR__ . '/Drivers/' . self::$types[$type] . '.php';
            }
            self::$instances[$type] = new $class($manager);
        }
        return self::$instances[$type];
    }
}
