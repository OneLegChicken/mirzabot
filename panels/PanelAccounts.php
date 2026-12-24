<?php

trait PanelAccounts
{
    function splitWireguardLinks($panel, $result)
    {
        if (!is_array($result) || ($panel['type'] != "x-ui_single" && !($panel['type'] == "marzban" && $panel['version_panel'] == "1"))) {
            return $result;
        }
        $isWireguard = fn($link) => stripos(trim((string) $link), 'wireguard://') === 0;
        $result['wireguard'] = [];
        foreach (['configs', 'links'] as $key) {
            if (is_array($result[$key] ?? null)) {
                $result['wireguard'] = array_values(array_unique(array_merge($result['wireguard'], array_filter($result[$key], $isWireguard))));
                $result[$key] = array_values(array_filter($result[$key], fn($link) => !$isWireguard($link)));
            }
        }
        return $result;
    }
    function createUser($name_panel, $code_product, $usernameC, array $Data_Config, ?string $invoiceId = null)
    {
        $Output = [];
        global $pdo, $domainhosts, $textbotlang;
        if (strlen($usernameC) < 3) {
            return array(
                "status" => "Unsuccessful",
                "msg" => "Username must be at least 3 characters long."
            );
        }
        // input time expire timestep use $Data_Config
        // input data_limit byte use $Data_Config
        // input username use $Data_Config
        // input from_id use $Data_Config
        // input type config use $Data_Config
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        if ($Get_Data_Panel == false) {
            $Output['status'] = 'Unsuccessful';
            $Output['msg'] = 'Panel Not Found';
            return $Output;
        }
        if ($Get_Data_Panel['subvip'] == "onsubvip") {
            $invoice = $invoiceId !== null && isNodeXPanel($Get_Data_Panel)
                ? select("invoice", "*", "id_invoice", $invoiceId, "select")
                : select("invoice", "*", "username", $usernameC, "select");
        } else {
            $invoice = false;
        }
        if (!in_array($code_product, ["usertest", $textbotlang['users']['customSellVolume']['btnVolume'], "customvolume"])) {

            $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :name_panel OR Location = '/all')  AND code_product = :code_product");
            $stmt->bindParam(':name_panel', $name_panel);
            $stmt->bindParam(':code_product', $code_product);
            $stmt->execute();
            $Get_Data_Product = $stmt->fetch(PDO::FETCH_ASSOC);
        } else {
            if ($code_product == "usertest") {
                $Get_Data_Product['name_product'] = "usertest";
            } else {
                $Get_Data_Product['name_product'] = false;
            }
            $Get_Data_Product['data_limit_reset'] = "no_reset";
        }
        $expire = $Data_Config['expire'];
        $data_limit = $Data_Config['data_limit'];
        $note = "{$Data_Config['from_id']} | {$Data_Config['username']} | {$Data_Config['type']}";
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->create(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $this->splitWireguardLinks($Get_Data_Panel, $result);
        }
        $Output['status'] = 'Unsuccessful';
        $Output['msg'] = 'Panel Not Found';
        return $Output;
    }
    function DataUser($name_panel, $username, ?array $invoice = null)
    {
        $Output = array();
        global $pdo, $domainhosts;
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        if (!$Get_Data_Panel || !is_array($Get_Data_Panel)) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => 'Panel Not Found'
            );
        }
        if (isset($Get_Data_Panel['subvip']) && $Get_Data_Panel['subvip'] == "onsubvip") {
            if ($invoice === null || !isNodeXPanel($Get_Data_Panel)) {
                $invoice = select("invoice", "*", "username", $username, "select");
            }
        } else {
            $invoice = false;
        }
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->read(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $this->splitWireguardLinks($Get_Data_Panel, $result);
        }
        $Output = array(
            'status' => 'Unsuccessful',
            'msg' => 'Panel Not Found'
        );
        return $Output;
    }
    function Revoke_sub($name_panel, $username, ?array $invoice = null)
    {
        $Output = array();
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->revokeSub(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $this->splitWireguardLinks($Get_Data_Panel, $result);
        }
        $Output = array(
            'status' => 'Unsuccessful',
            'msg' => 'Panel Not Found'
        );
        return $Output;
    }
    function RemoveUser($name_panel, $username)
    {
        $Output = array();
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->remove(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $result;
        }
        $Output = array(
            'status' => 'Unsuccessful',
            'msg' => 'Panel Not Found'
        );
        return $Output;
    }
    function Modifyuser($username, $name_panel, $config = array())
    {
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->modify(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $result;
        }
    }
    function Change_status($username, $name_panel, bool $disableOnly = false)
    {
        $DataUserOut = $this->DataUser($name_panel, $username);
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        if ($disableOnly && ($DataUserOut['status'] ?? '') !== 'active') {
            return $DataUserOut;
        }
        if ($DataUserOut['status'] == "Unsuccessful") {
            return array(
                'status' => 'Unsuccessful',
                'msg' => $DataUserOut['msg']
            );
        }
        if (!in_array($DataUserOut['status'], ["active", "disabled"])) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => "status invalid"
            );
        }
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->changeStatus(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $result;
        }

        return $Output;
    }
    function ResetUserDataUsage($username, $name_panel)
    {
        $panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        if ($panel == false) {
            return array(
                'status' => false,
                'msg' => 'data not found'
            );
        }
        $driver = PanelRegistry::driver($panel['type'], $this);
        if ($driver !== null && ($result = $driver->resetUsage(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $result;
        }
    }
}
