<?php
function promoBtn(string $label,string $cmd): array
{
    return ['text'=>mb_substr($label,0,60),'callback_data'=>'promo:'.$cmd];
}

function promoReply(string $uid,string $msg,array $rows): void
{
    sendmessage($uid,htmlspecialchars($msg,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),json_encode(['inline_keyboard'=>$rows]),'HTML');
}

function promoClubMenu(PDO $db,string $uid,string $cmd): void
{
    $report=clubReport($db,$uid);
    $rows=[];
    $msg="🏆 سطوح عمومی دائمی · کاربران فعال به جز مالک\n";
    if (preg_match('/^members:(base|near|[a-f0-9]{12}):(\d+)$/D',$cmd,$m)) {
        $members=$m[1]==='near'?$report['near']:($report['groups'][$m[1]]['members']??[]);
        $page=min(999999,(int)$m[2]);
        foreach (array_slice($members,10*$page,10) as $user) {
            $msg.="\n".$user['id'].' '.$user['label'].' · '.$user['tier']['title'].' · '.$user['count'].' خرید';
            if ($user['next']) $msg.=' · '.$user['left'].' تا '.$user['next']['title'];
        }
        if ($page) $rows[]=[promoBtn('قبلی','members:'.$m[1].':'.($page-1))];
        if (count($members)>10*($page+1)) $rows[]=[promoBtn('بعدی','members:'.$m[1].':'.($page+1))];
        $rows[]=[promoBtn('سطوح','club')];
    } else {
        $msg.="برآورد تخفیف با نرخ فعلی روی قیمت‌های ثبت‌شده ۳۰ روز اخیر، قبل از سقف‌ها و تخفیف‌های دیگر\n";
        foreach ($report['groups'] as $id=>$g) {
            $r=$g['tier'];
            $msg.="\n".$r['title'].' · '.$r['minimum'].'+ · '.$r['percent'].'٪ · '.number_format($g['estimate']).' تومان';
            $rows[]=[promoBtn('👥 '.$r['title'].' · '.count($g['members']),'members:'.$id.':0')];
        }
        $rows[]=[promoBtn('یک خرید تا ارتقا · '.count($report['near']),'members:near:0')];
        $alerts=clubAlerts($db);
        $rows[]=[promoBtn($alerts?'توقف اعلان ارتقا':'فعال‌سازی اعلان ارتقا','confirmalerts:'.(int)!$alerts)];
    }
    $rows[]=[promoBtn('بازگشت','list:0')];
    promoReply($uid,$msg,$rows);
}

function promoFlow(PDO $db,string $uid,string $cmd,string $text): void
{
    $cancel=[promoBtn('لغو','list:0')];
    $kinds=['all'=>'همه','first'=>'خرید اول','buy'=>'خرید','renew'=>'تمدید','loyal'=>'وفاداری','inactive'=>'بازگشت'];
    $labels=['title'=>'نام کمپین','percent'=>'درصد تخفیف (۱ تا ۱۰۰)','minimum'=>'حداقل خرید موفق','days'=>'روز از آخرین خرید',
        'weekdays'=>'روزها · پنجشنبه و جمعه 45','start'=>'شروع شمسی 1405/10/01 12:00','end'=>'پایان شمسی 1405/10/01 12:00',
        'daily'=>'بودجه روزانه به تومان · صفر نامحدود','budget'=>'بودجه کل به تومان · صفر نامحدود',
        'uid'=>'کاربر','server'=>'سرور','sku'=>'محصول','operation'=>'خرید یا تمدید','campaign'=>'پیش‌نویس اختیاری'];
    $optional=['weekdays','start','end','uid','server','sku'];
    $selectors=['uid'=>'user','server'=>'server','sku'=>'product'];
    if ($cmd==='new') {
        $rows=[];
        foreach ($kinds as $key=>$name) $rows[]=[promoBtn($name,'new:'.$key)];
        $rows[]=$cancel;
        promoReply($uid,'نوع کمپین را انتخاب کنید',$rows);
        return;
    }
    $query='';
    if (str_starts_with($cmd,'new:') && isset($kinds[substr($cmd,4)])) {
        $kind=substr($cmd,4);
        $steps=['title','percent'];
        if ($kind==='loyal') $steps[]='minimum';
        if ($kind==='inactive') $steps[]='days';
        $state=['mode'=>'create','values'=>['kind'=>$kind],'steps'=>array_merge($steps,$optional,['daily','budget'])];
    } elseif ($cmd==='preview') {
        $state=['mode'=>'preview','values'=>[],'steps'=>['uid','server','sku','operation','campaign']];
    } elseif (preg_match('/^budget:([a-f0-9]{12})$/D',$cmd,$m) && isset(promoRules($db)[$m[1]])) {
        $state=['mode'=>'budget','values'=>['campaign'=>$m[1]],'steps'=>['daily','budget']];
    } else {
        $raw=promoSql($db,"SELECT value FROM config WHERE scope='promo_flow' AND name=?",[$uid])->fetchColumn();
        $state=json_decode($raw?:'{}',true);
        if (($state['expires']??0)<time()) throw new InvalidArgumentException();
        $field=$state['steps'][0]??'save';
        if ($cmd==='input') {
            if (isset($selectors[$field])) $query=$text;
            elseif (in_array($field,['save','operation','campaign'],true)) throw new InvalidArgumentException();
            else {
                $value=trim($text);
                if (in_array($field,['daily','budget','minimum','days','percent'],true) && !ctype_digit($value)) throw new InvalidArgumentException();
                if (in_array($field,['start','end'],true)) promoTime($value);
            }
        } elseif (preg_match('/^pick:([a-f0-9]+):(\d+)$/D',$cmd,$m) && $m[1]===$state['nonce'] && isset($state['choices'][$m[2]])) {
            $value=$state['choices'][$m[2]];
        } else throw new InvalidArgumentException();
        if (isset($value)) {
            if ($field==='save') {
                if (!promoSql($db,"DELETE FROM config WHERE scope='promo_flow' AND name=? AND value=?",[$uid,$raw])->rowCount()) throw new RuntimeException();
                step('home',$uid);
                promoChange($db,$uid,$state['mode'],$state['values']);
                promoReply($uid,$state['mode']==='budget'?'بودجه ثبت شد':'پیش‌نویس ذخیره شد · متوقف',[[promoBtn('کمپین‌ها','list:0')]]);
                return;
            }
            $name=$state['mode']==='create'?(['uid'=>'customer','sku'=>'product','server'=>'panel'][$field]??$field):$field;
            $state['values'][$name]=$value;
            array_shift($state['steps']);
        }
    }
    $field=$state['steps'][0]??'save';
    $v=$state['values'];
    $options=[];
    $msg=$labels[$field]??'';
    if (isset($selectors[$field])) {
        $msg.=' · برای جست‌وجو نام یا کد را ارسال کنید';
        foreach (array_slice(promoOptions($db,$selectors[$field],$query,$v['uid']??$v['customer']??'',$v['server']??$v['panel']??''),0,8) as $item) {
            $options[]=[$item['label'].' · '.$item['id'],(string)$item['id']];
        }
    } elseif ($field==='operation') $options=[['خرید','buy'],['تمدید','renew']];
    elseif ($field==='campaign') {
        $options[]=['فقط کمپین‌های فعال',''];
        foreach (promoRules($db) as $id=>$r) if (!$r['enabled']) $options[]=[$r['title'],(string)$id];
    } elseif ($field==='save') {
        if ($state['mode']==='preview') {
            $price=promoResult(promoPreview($db,$v));
            step('home',$uid);
            promoSql($db,"DELETE FROM config WHERE scope='promo_flow' AND name=?",[$uid]);
            promoReply($uid,$price,[[promoBtn('محاسبه مجدد','preview'),promoBtn('بازگشت','list:0')]]);
            return;
        }
        if ($state['mode']==='create') promoRule($v);
        $msg="بررسی و ثبت\n";
        foreach ($v as $key=>$val) $msg.=($labels[$key]??$key).' · '.($val===''?'—':$val)."\n";
        $options[]=['ثبت','yes'];
    }
    if ($state['mode']==='create' && in_array($field,$optional,true)) $options[]=['بدون محدودیت',''];
    $state['nonce']=bin2hex(random_bytes(5));
    $state['expires']=time()+900;
    $state['choices']=[];
    $rows=[];
    foreach ($options as [$label,$val]) {
        $rows[]=[promoBtn($label,'pick:'.$state['nonce'].':'.count($state['choices']))];
        $state['choices'][]=$val;
    }
    $rows[]=$cancel;
    promoSql($db,"REPLACE INTO config(scope,name,value) VALUES ('promo_flow',?,?)",[$uid,json_encode($state,JSON_THROW_ON_ERROR)]);
    step('promo_input',$uid);
    promoReply($uid,$msg,$rows);
}
