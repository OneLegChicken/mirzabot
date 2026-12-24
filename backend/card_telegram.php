<?php
// Telegram handlers are reached only from the private administrator branch.
function cardLabels(bool $fa): array
{
    $pairs = [
        'title'=>['تأیید خودکار کارت به کارت','Card receipt approval'],
        'warning'=>['پرداخت بانکی بررسی نمی‌شود. پس از تأیید خودکار، رسید را با گردش حساب تطبیق دهید.','Timed approval does not check the bank. Compare each receipt with your statement.'],
        'off'=>['خاموش','Off'], 'all'=>['برای همه','Everyone'],
        'returning'=>['برای همه به جز خرید اول','Except first purchase'],
        'minimum'=>['حداقل خرید تأییدشده','Minimum verified purchases'],
        'maximum'=>['سقف مبلغ با کارمزد (۰ بدون سقف)','Maximum including fees (0 unlimited)'],
        'minutes'=>['زمان انتظار (دقیقه)','Delay in minutes'],
        'daily'=>['سقف هر کاربر در ۲۴ ساعت','Per customer in 24 hours'],
        'pending'=>['در انتظار بررسی','Pending review'],
        'limit'=>['سقف بررسی‌نشده هر کاربر','Unreviewed per customer'],
        'verified'=>['تأیید شده','Verified'], 'fraud'=>['رسید جعلی','Fraudulent'],
        'verify'=>['تأیید نهایی','Verify receipt'], 'block'=>['مسدودسازی کاربر','Block customer'],
        'suspend'=>['تعلیق سرویس مرتبط','Suspend linked service'],
        'reverse'=>['برگشت اعتبار کیف پول','Reverse wallet credit'],
        'history'=>['سابقه پرداخت‌ها','Payment history'], 'next'=>['بعدی','Next'],
        'back'=>['بازگشت','Back'], 'menu'=>['تنظیمات رسید','Receipt settings'],
        'confirm'=>['تأیید عملیات','Confirm action'], 'saved'=>['انجام شد','Saved'],
        'empty'=>['رسیدی نیست','No receipts'], 'photo'=>['تصویر رسید','Receipt image'],
        'failed'=>['انجام نشد. وضعیت رسید، تحویل و موجودی را بررسی کنید.','Not completed. Check review status, delivery and available balance.'],
        'customer'=>['کاربر','Customer'], 'amount'=>['مبلغ','Amount'],
        'count'=>['خرید تأییدشده','Verified purchases'], 'save'=>['ذخیره تنظیمات','Save settings'],
        'exceptions'=>['استثناها و فهرست مجاز','Exceptions and allowlist'],
        'manual'=>['رسید ردشده نیاز به بررسی دستی دارد. رسید جعلی مانع تأیید خودکار بعدی می‌شود.','A rejection requires manual review. Fraud disables future automatic approval.'],
        'input'=>['عدد وارد کنید','Enter a number'], 'credit'=>['اعتبار ثبت شده','Recorded wallet credit'],
    ];
    return array_map(static fn($v)=>$v[$fa ? 0 : 1],$pairs);
}

function cardButton(string $title, string $action): array
{
    return ['text'=>$title,'callback_data'=>'cr:' . $action];
}

function cardTelegramMenu(string $admin): void
{
    global $user;
    $l = cardLabels(($user['lang'] ?? 'fa') === 'fa');
    $policy = cardPolicy();
    $rows = [];
    foreach (['off','all','returning'] as $mode) {
        $rows[] = [cardButton(($policy['mode'] === $mode ? '✅ ' : '') . $l[$mode], 'mode:' . $mode)];
    }
    foreach (['minutes','minimum','maximum','daily','pending'] as $key) {
        $rows[] = [cardButton($l[$key === 'pending' ? 'limit' : $key] . ' · ' . $policy[$key], 'set:' . $key)];
    }
    $rows[] = [['text'=>$l['exceptions'],'callback_data'=>'paygwopt-excludeUserAutoConfirm']];
    $rows[] = [cardButton($l['pending'],'list:pending:0'),cardButton($l['fraud'],'list:fraud:0')];
    $rows[] = [cardButton($l['verified'],'list:verified:0'),['text'=>$l['back'],'callback_data'=>'paygwlist']];
    sendmessage($admin, $l['title'] . "\n" . $l['warning'] . "\n" . $l['manual'], json_encode(['inline_keyboard'=>$rows]), null);
}

function cardSummary(PDO $db, array $p, array $l): string
{
    return $l['title'] . ' #' . $p['id'] . ' · ' . $l[$p['receipt_review']]
        . "\n" . $l['customer'] . ' ' . $p['id_user'] . ' · ' . $l['amount'] . ' ' . number_format(cardAmount($p))
        . "\n" . $l['count'] . ' ' . cardVerifiedCount($db, $p['id_user'])
        . ' · ' . $l['credit'] . ' ' . number_format($p['receipt_credit'])
        . "\n" . $l['minutes'] . ' ' . (int)(($p['receipt_auto_at'] - strtotime($p['at_updated'])) / 60)
        . "\n" . date('Y-m-d H:i:s', $p['receipt_auto_at']) . ' · ' . $p['fulfillment_status'];
}

function cardSendReview(PDO $db, string $admin, array $p, array $l): void
{
    $rows = [];
    foreach (cardActions($p) as $action) $rows[] = [cardButton($l[$action], 'ask:' . $action . ':' . $p['id'])];
    $rows[] = [cardButton($l['history'],'history:' . $p['id']),cardButton($l['menu'],'menu')];
    $msg = cardSummary($db,$p,$l);
    $keys = json_encode(['inline_keyboard'=>$rows]);
    $sent = telegram('sendPhoto',['chat_id'=>$admin,'photo'=>$p['receipt_file_id'],'caption'=>$msg,'reply_markup'=>$keys]);
    if (empty($sent['ok'])) sendmessage($admin, $msg, $keys, null);
}

function cardNotify(PDO $db, int $id, string $owner, string $chat, $topic): void
{
    $p = cardReceipt($db,$id);
    if (!$p) return;
    $lang = cardQuery($db,'SELECT lang FROM user WHERE id=?',[$owner])->fetchColumn();
    $l = cardLabels(!$lang || $lang === 'fa');
    if ($owner !== '') cardSendReview($db,$owner,$p,$l);
    if (!isTelegramChatIdEmpty($chat) && $chat !== $owner) {
        telegram('sendmessage',['chat_id'=>$chat,'message_thread_id'=>$topic,'text'=>cardSummary($db,$p,$l)]);
    }
}

function cardTelegramHandle(PDO $db, string $admin, string $data, string $text, string $step): void
{
    global $callback_query_id, $user;
    $l = cardLabels(($user['lang'] ?? 'fa') === 'fa');
    $actor = 'tg:' . $admin;
    $reply = static function(string $body, array $rows = []) use ($admin,$l) {
        $rows[] = [cardButton($l['menu'],'menu')];
        sendmessage($admin,$body,json_encode(['inline_keyboard'=>$rows]),null);
    };
    if ($data !== '') telegram('answerCallbackQuery',['callback_query_id'=>$callback_query_id]);
    step('home',$admin);
    if (preg_match('/^cr:mode:(all|off|returning)$/D',$data,$m)) {
        if (!cardSavePolicy($db,['mode'=>$m[1]] + cardPolicy(),$actor)) $reply($l['failed']);
    } elseif (preg_match('/^cr:set:(minimum|maximum|minutes|daily|pending)$/D',$data,$m)) {
        step('cr_input_' . $m[1],$admin);
        $reply($l[$m[1] === 'pending' ? 'limit' : $m[1]] . "\n" . $l['input']);
        return;
    } elseif ($data === '' && preg_match('/^cr_input_(minimum|maximum|minutes|daily|pending)$/D',$step,$m)) {
        $ok = cardSavePolicy($db,[$m[1]=>convertPersianNumbersToEnglish(trim($text))] + cardPolicy(),$actor);
        $reply($l[$ok ? 'saved':'failed']);
        return;
    } elseif (preg_match('/^cr:list:(pending|verified|fraud):(\d{1,8})$/D',$data,$m)) {
        $offset = (int)$m[2];
        $payments = cardQueue($db,$m[1],$offset);
        $rows = [];
        foreach (array_slice($payments,0,5) as $p) {
            $rows[] = [cardButton('#' . $p['id'] . ' · ' . $p['id_user'] . ' · ' . number_format(cardAmount($p)), 'show:' . $p['id'])];
        }
        if (count($payments)>5) $rows[] = [cardButton($l['next'],'list:' . $m[1] . ':' . ($offset+5))];
        $reply($l[$payments ? $m[1] : 'empty'],$rows);
        return;
    } elseif (preg_match('/^cr:(show|history|ask:(?:verify|fraud|reverse|block|suspend)|do:(?:verify|fraud|reverse|block|suspend)):(\d+)$/D',$data,$m)) {
        $id = (int)$m[2];
        $p = cardReceipt($db,$id);
        if (!$p) { $reply($l['failed']); return; }
        if ($m[1] === 'history') {
            $lines = [$l['history'] . ' · ' . $p['id_user']];
            foreach (cardHistory($db,$p['id_user']) as $row) $lines[] = $row;
            $reply(implode("\n",$lines),[[cardButton($l['back'],'show:' . $id)]]);
            return;
        }
        if ($m[1] !== 'show') {
            [$verb,$action] = explode(':',$m[1]);
            if (!in_array($action,cardActions($p),true)) { $reply($l['failed']); return; }
            if ($verb === 'ask') {
                $reply(cardSummary($db,$p,$l) . "\n" . $l[$action] . '?',[
                    [cardButton($l['confirm'],'do:' . $action . ':' . $id),cardButton($l['back'],'show:' . $id)]]);
                return;
            }
            $ok = cardReview($db,$id,$action,$actor,'cardSuspendInvoice');
            $reply($l[$ok ? 'saved':'failed']);
            $p = cardReceipt($db,$id);
        }
        cardSendReview($db,$admin,$p,$l);
        return;
    }
    cardTelegramMenu($admin);
}

function cardHistory(PDO $db, string $uid): array
{
    $lines = [];
    foreach (cardQuery($db, 'SELECT id,price,Payment_Method,payment_Status,receipt_review,fulfillment_status
        FROM payment_report WHERE id_user=? ORDER BY id DESC LIMIT 10',[$uid]) as $r) {
        $lines[] = '#' . $r['id'] . ' · ' . number_format((int)$r['price']) . ' · ' . $r['Payment_Method']
            . ' · ' . $r['payment_Status'] . ' ' . $r['fulfillment_status'] . ' ' . $r['receipt_review'];
    }
    return $lines;
}
