<?php

trait PanelRenewals
{
    function extend($Method_extend, $new_limit, $time_day, $username, $code_product, $name_panel, ?array $paymentInvoice = null)
    {
        $panel = select("marzban_panel", "*", "code_panel", $name_panel, "select");
        $product = select("product", "*", "code_product", $code_product, "select");
        $invoice = $paymentInvoice ?? select("invoice", "*", "username", $username, "select");
        if ($code_product == "custom_volume")
            $product = true;
        if ($panel == false || $product == false) {
            return array(
                'status' => false,
                'msg' => 'data not found',
                'delivery_safe_retry' => true
            );
        }
        $data_user = $this->DataUser($panel['name_panel'], $username, $paymentInvoice);
        if ($data_user['status'] == "Unsuccessful") {
            return array(
                'status' => false,
                'msg' => $data_user['msg'],
                'delivery_safe_retry' => true
            );
        }
        $notifctions = json_encode(array(
            'volume' => false,
            'time' => false,
        ));
        if ($paymentInvoice === null) {
            update("invoice", "notifctions", $notifctions, 'id_invoice', $invoice['id_invoice']);
        }
        $data_limit_old = $data_user['data_limit'];
        $time_old = $data_user['expire'];
        $time_old_raw = $time_old; // real expiry, before it is clamped to "now" below
        $time_old = time() - $time_old > 0 ? time() : $time_old;
        $data_limit_new = $new_limit == 0 ? 0 : $new_limit * pow(1024, 3);
        $data_limit_new_add = $new_limit == 0 ? 0 : $data_limit_old + ($new_limit * pow(1024, 3));
        $time_new = $time_day == 0 ? 0 : time() + $time_day * 86400;
        $time_old = $time_old == 0 ? time() : $time_old;
        $time_new_add = $time_day == 0 ? 0 : $time_old + ($time_day * 86400);
        //inboud and proxies
        $inbound_id = isset($panel['inboundid']) ? $panel['inboundid'] : 1;
        $inbounds = is_string($panel['inbounds']) ? json_decode($panel['inbounds']) : "{}";
        $inbounds = $product['inbounds'] != null ? json_decode($product['inbounds']) : $inbounds;
        if ($paymentInvoice === null) {
            if ($panel['type'] != "WGDashboard") {
                update("invoice", 'user_info', null, "username", $username);
            }
            update("invoice", 'uuid', null, "username", $username);
            update("invoice", 'Status', "active", "username", $username);
        }
        $Method_extend = extendMethodKey($Method_extend);
        if ($Method_extend == "smartRenew") {
            // Renewed before the period ended: carry over the remaining volume and time.
            // Renewed after it ended: start completely fresh.
            $alreadyExpired = intval($time_old_raw) > 0 && intval($time_old_raw) < time();
            $Method_extend = $alreadyExpired ? "resetVolumeTime" : "addTimeConvertVolume";
        }
        if ($Method_extend == "resetVolumeTime") {
            $reset = $this->ResetUserDataUsage($username, $panel['name_panel']);
            if ($reset['status'] == false) {
                return array(
                    'status' => false,
                    'msg' => 'error reset : ' . $reset['msg']
                );
            }
        } elseif ($Method_extend == "addTimeVolumeNextMonth") {
            $data_limit_new = $data_limit_new_add;
            $time_new = $time_new_add;
        } elseif ($Method_extend == "resetTimeAddVolume") {
            $data_limit_new = $data_limit_new_add;
        } elseif ($Method_extend == "resetVolumeAddTime") {
            $reset = $this->ResetUserDataUsage($username, $panel['name_panel']);
            if ($reset['status'] == false) {
                return array(
                    'status' => false,
                    'msg' => 'error reset : ' . $reset['msg']
                );
            }
            $time_new = $time_new_add;
        } elseif ($Method_extend == "addTimeConvertVolume") {
            $reset = $this->ResetUserDataUsage($username, $panel['name_panel']);
            if ($reset['status'] == false) {
                return array(
                    'status' => false,
                    'msg' => 'error reset : ' . $reset['msg']
                );
            }
            $time_new = $time_new_add;
            $data_limit_last = $data_user['data_limit'] - $data_user['used_traffic'];
            $data_limit_last = $data_limit_last < 0 ? 0 : $data_limit_last;
            // an unlimited plan (0) must stay unlimited, so the leftover volume is only carried over for limited plans
            if ($data_limit_new != 0) {
                $data_limit_new = $data_limit_new + $data_limit_last;
            }
        }
        $driver = PanelRegistry::driver($panel['type'], $this);
        if ($driver !== null && ($result = $driver->extendService(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $result;
        }
        $extend = $this->Modifyuser($username, $panel['name_panel'], $data);
        if ($extend['status'] == false) {
            return array(
                'status' => false,
                'msg' => $extend['msg']
            );
        }
        return $extend;
    }
    function extra_volume($username_account, $code_panel, $limit_volume_new, ?array $paymentInvoice = null)
    {
        $panel = select("marzban_panel", "*", "code_panel", $code_panel, "select");
        $invoice = $paymentInvoice ?? select("invoice", "*", "username", $username_account, "select");
        if ($panel == false) {
            return array(
                'status' => false,
                'msg' => 'data not found',
                'delivery_safe_retry' => true
            );
        }
        $notif_value = json_decode($invoice['notifctions'], true);
        $notifctions = json_encode(array(
            'volume' => false,
            'time' => $notif_value['time'],
        ));
        if ($paymentInvoice === null) {
            update("invoice", "notifctions", $notifctions, 'id_invoice', $invoice['id_invoice']);
        }
        $user_info = $this->DataUser($panel['name_panel'], $username_account, $paymentInvoice);
        if ($user_info['status'] == "Unsuccessful") {
            return array(
                'status' => false,
                'msg' => $user_info['msg'],
                'delivery_safe_retry' => true
            );
        }
        $old_limit_volume = $user_info['data_limit'];
        $new_limit = $limit_volume_new == 0 ? 0 : ($limit_volume_new * pow(1024, 3)) + $old_limit_volume;
        $inbound_id = isset($panel['inboundid']) ? $panel['inboundid'] : 1;
        $inbounds = is_string($panel['inbounds']) ? json_decode($panel['inbounds']) : "{}";
        if ($paymentInvoice === null) {
            if ($panel['type'] != "WGDashboard") {
                update("invoice", 'user_info', null, "username", $username_account);
            }
            update("invoice", 'uuid', null, "username", $username_account);
            update("invoice", 'Status', "active", "username", $username_account);
        }
        $driver = PanelRegistry::driver($panel['type'], $this);
        if ($driver !== null && ($result = $driver->extraVolume(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $result;
        }
        $extra_volume = $this->Modifyuser($username_account, $panel['name_panel'], $data);
        if ($extra_volume['status'] == false) {
            return array(
                'status' => false,
                'msg' => $extra_volume['msg']
            );
        }
        return $extra_volume;
    }
    function extra_time($username_account, $code_panel, $limit_time_new, ?array $paymentInvoice = null)
    {
        $panel = select("marzban_panel", "*", "code_panel", $code_panel, "select");
        $invoice = $paymentInvoice ?? select("invoice", "*", "username", $username_account, "select");
        if ($panel == false) {
            return array(
                'status' => false,
                'msg' => 'data not found',
                'delivery_safe_retry' => true
            );
        }
        $notif_value = json_decode($invoice['notifctions'], true);
        $notifctions = json_encode(array(
            'volume' => $notif_value['volume'],
            'time' => false,
        ));
        if ($paymentInvoice === null) {
            update("invoice", "notifctions", $notifctions, 'id_invoice', $invoice['id_invoice']);
        }
        $user_info = $this->DataUser($panel['name_panel'], $username_account, $paymentInvoice);
        if ($user_info['status'] == "Unsuccessful") {
            return array(
                'status' => false,
                'msg' => $user_info['msg'],
                'delivery_safe_retry' => true
            );
        }
        $old_limit_time = $user_info['expire'];
        $old_limit_time = time() - $old_limit_time > 0 ? time() : $old_limit_time;
        $new_limit = $limit_time_new == 0 ? 0 : $limit_time_new * 86400 + $old_limit_time;
        $inbound_id = isset($panel['inboundid']) ? $panel['inboundid'] : 1;
        $inbounds = is_string($panel['inbounds']) ? json_decode($panel['inbounds']) : "{}";
        if ($paymentInvoice === null) {
            if ($panel['type'] != "WGDashboard") {
                update("invoice", 'user_info', null, "username", $username_account);
            }
            update("invoice", 'uuid', null, "username", $username_account);
            update("invoice", 'Status', "active", "username", $username_account);
        }
        $driver = PanelRegistry::driver($panel['type'], $this);
        if ($driver !== null && ($result = $driver->extraTime(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $result;
        }
        $extra_time = $this->Modifyuser($username_account, $panel['name_panel'], $data);
        if ($extra_time['status'] == false) {
            return array(
                'status' => false,
                'msg' => $extra_time['msg']
            );
        }
        return $extra_time;
    }
}
