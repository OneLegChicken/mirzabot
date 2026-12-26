<?php
// The global policy and personal preferences have separate namespaces.
function dashboardPolicy(PDO $db): string
{
    $mode=$db->query("SELECT value FROM config WHERE scope='dashboard' AND name='mode'")->fetchColumn();
    return in_array($mode,['classic','modern','choice'],true) ? $mode : 'classic';
}

function dashboardSetPolicy(PDO $db,string $actor,string $owner,string $mode): void
{
    if ($actor!==$owner || !ctype_digit($actor) || !in_array($mode,['classic','modern','choice'],true)) {
        throw new InvalidArgumentException('Invalid dashboard change');
    }
    require_once __DIR__.'/audit_schema.php';
    panelAccessSchema($db);
    $db->beginTransaction();
    try {
        promoSql($db,"REPLACE INTO config(scope,name,value) VALUES ('dashboard','mode',?)",[$mode]);
        promoSql($db,"INSERT INTO panel_audit(occurred,actor,event_name,outcome,subject,detail,address)
            VALUES (?,?,'dashboard.mode','success','telegram',?,'')",[time(),$actor,$mode]);
        $db->commit();
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}

function dashboardMode(PDO $db,string $uid,string $requested=''): array
{
    $policy=dashboardPolicy($db);
    if ($policy!=='choice') return [$policy,false];
    if (in_array($requested,['classic','modern'],true)) {
        promoSql($db,"REPLACE INTO config(scope,name,value) VALUES ('dashboard_user',?,?)",[$uid,$requested]);
    }
    $saved=promoSql($db,"SELECT value FROM config WHERE scope='dashboard_user' AND name=?",[$uid])->fetchColumn();
    return [$saved==='classic'?'classic':'modern',true];
}

function dashboardAdmin(PDO $db,string $uid,string $owner,string $data): void
{
    if ($uid!==$owner || !ctype_digit($uid)) return;
    $labels=['classic'=>'کلاسیک · Classic','modern'=>'مدرن · Modern','choice'=>'انتخاب کاربر · Customer choice'];
    $rows=[];
    $mode=dashboardPolicy($db);
    $body="📱 نمای منوی مشتریان / Customer dashboard\n✅ ".$labels[$mode].
        "\nدر حالت انتخاب کاربر، نمای اولیه مدرن است.\nCustomer choice starts in Modern. /classic · /modern";
    if (preg_match('/^dashadmin:(pick|save):(classic|modern|choice)$/D',$data,$m)) {
        if ($m[1]==='pick') {
            $rows[]=[['text'=>'✅ تأیید / Confirm · '.$labels[$m[2]],'callback_data'=>'dashadmin:save:'.$m[2]]];
            $rows[]=[['text'=>'لغو / Cancel','callback_data'=>'dashadmin:menu']];
        } else {
            dashboardSetPolicy($db,$uid,$owner,$m[2]);
            $mode=$m[2];
            $body='✅ ذخیره شد / Saved · '.$labels[$mode];
        }
    }
    if (!$rows) {
        foreach ($labels as $key=>$label) {
            $rows[]=[['text'=>($key===$mode?'✓ ':'').$label,'callback_data'=>'dashadmin:pick:'.$key]];
        }
        $rows[]=[['text'=>'⚙️ مدیریت / Admin','callback_data'=>'admin']];
    }
    sendmessage($uid,$body,json_encode(['inline_keyboard'=>$rows]),null);
}

function dashboardLabels(string $lang): array
{
    return match ($lang) {
        'en'=>['Main menu','Wallet','toman','Loyalty','Shop & renew','My account','More','Classic view','Modern view'],
        'ar'=>['القائمة الرئيسية','المحفظة','تومان','الولاء','الشراء والتجديد','حسابي','المزيد','العرض التقليدي','العرض الحديث'],
        'ru'=>['Главное меню','Баланс','томанов','Клуб','Покупки и продление','Мой аккаунт','Ещё','Классический вид','Новый вид'],
        'zh'=>['主菜单','钱包','托曼','会员等级','购买和续订','我的账户','更多','经典视图','现代视图'],
        default=>['منوی اصلی','موجودی کیف پول','تومان','باشگاه مشتریان','خرید و تمدید','حساب من','بیشتر','نمای کلاسیک','نمای مدرن'],
    };
}

// Only the already filtered main keyboard may supply shop actions. Never
// accept arbitrary callback names, prices, user IDs or markup from a client.
function dashboardActions(array $rows,array $labels): array
{
    $actions=[];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        foreach ($row as $item) {
            $key=$item['text']??null;
            if (is_string($key) && !empty($labels[$key])) $actions[$key]=$labels[$key];
        }
    }
    return $actions;
}

function dashboardBlocks(array $words,array $actions,int $balance,array $tier,string $orders,?string $admin,bool $choice): array
{
    $cell=static fn($text)=>['text'=>$text,'align'=>'center','valign'=>'middle'];
    $button=static fn($text,$data)=>['text'=>trim(strip_tags($text)),'callback_data'=>$data];
    $blocks=[
        ['type'=>'heading','size'=>2,'text'=>'🏠 '.$words[0]],
        ['type'=>'table','is_compact'=>true,'is_striped'=>true,'cells'=>[
            [$cell('💰 '.$words[1]),$cell(number_format($balance).' '.$words[2])],
            [$cell('🏆 '.$words[3]),$cell($tier['title'].' · '.$tier['percent'].'%')],
        ]],
    ];
    $groups=[4=>[],5=>[],6=>[]];
    foreach ($actions as $key=>$label) {
        $item=$button($label,'dash:go:'.$key);
        if ($key==='text_Purchased_services') {
            $blocks[]=['type'=>'buttons','buttons'=>[$item]];
            continue;
        }
        $group=match ($key) {
            'text_sell','text_extend','text_Tariff_list','text_usertest','accountwallet'=>4,
            'text_affiliates','text_wheel_luck','text_agentpanel','text_requestagent'=>5,
            default=>6,
        };
        $groups[$group][]=$item;
    }
    if (isset($actions['accountwallet'])) $groups[5][]=$button('👤 '.$words[5],'dash:account');
    $groups[5][]=$button('🏆 '.$words[3],'club_status');
    $groups[5][]=$button($orders,'trackorders:1');
    if ($admin!==null) $groups[6][]=$button($admin,'admin');
    foreach ($groups as $title=>$items) {
        if (!$items) continue;
        $blocks[]=['type'=>'heading','size'=>4,'text'=>$words[$title]];
        foreach (array_chunk($items,2) as $pair) $blocks[]=['type'=>'buttons','buttons'=>$pair];
    }
    if ($choice) $blocks[]=['type'=>'buttons','buttons'=>[$button('◻️ '.$words[7],'dash:classic')]];
    return ['blocks'=>$blocks];
}

function dashboardSend(PDO $db,string $uid,array $user,array $actions,array $lang,bool $admin,bool $choice): bool
{
    try {
        $levels=clubLevels(promoRules($db));
        $tier=clubPosition($levels,$levels ? promoHistory($db,$uid)[0] : 0)['tier'];
        $payload=dashboardBlocks(dashboardLabels($user['lang']??'fa'),$actions,(int)($user['Balance']??0),
            $tier,$lang['users']['orderTracking']['button'],$admin?$lang['Admin']['panelAdmin']:null,$choice);
        $result=telegram('sendRichMessage',[
            'chat_id'=>$uid,'rich_message'=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
            'reply_markup'=>json_encode(['remove_keyboard'=>true]),
        ]);
        return !empty($result['ok']);
    } catch (Throwable $e) {
        error_log('Dashboard unavailable, using classic menu');
        return false;
    }
}

// A failed rich request must always leave a complete, usable classic keyboard.
function dashboardClassicKeyboard(string $keyboard,bool $choice,string $modern): string
{
    if (!$choice) return $keyboard;
    $markup=json_decode($keyboard,true);
    if (isset($markup['keyboard'])) $markup['keyboard'][]=[['text'=>'✨ '.$modern]];
    else $markup['inline_keyboard'][]=[['text'=>'✨ '.$modern,'callback_data'=>'dash:modern']];
    return json_encode($markup);
}

function dashboardHome(PDO $db,string $uid,array $user,array $actions,array $lang,bool $admin,
    string $keyboard,bool $back=false,bool $summary=false): void
{
    [$mode,$choice]=dashboardMode($db,$uid);
    if ($mode==='modern' && dashboardSend($db,$uid,$user,$actions,$lang,$admin,$choice)) return;
    $classic=dashboardClassicKeyboard($keyboard,$choice,dashboardLabels($user['lang']??'fa')[8]);
    sendmessage($uid,$lang['users'][$back?'back':'text_start'],$classic,'html');
    if ($summary) {
        $account=buildAccountSummary($uid);
        if ($account!==null) sendmessage($uid,$account,null,'html');
    }
}
