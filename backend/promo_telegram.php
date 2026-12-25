<?php
require_once __DIR__.'/promo_menu.php';
function promoTelegram(PDO $db,string $uid,string $data,string $text): void
{
    $rows=[];
    $msg="🎁 کمپین‌ها / Promotions\n";
    $button=static fn($label,$cmd)=>['text'=>$label,'callback_data'=>'promo:'.$cmd];
    $page=0;
    $filter='list';
    try {
        $cmd=substr($data,6);
        if (preg_match('/^(new|preview|input|pick|budget)(:|$)/D',$cmd)) {
            promoFlow($db,$uid,$cmd,$text);
            return;
        }
        if ($cmd==='club' || str_starts_with($cmd,'members:')) {
            promoClubMenu($db,$uid,$cmd);
            return;
        }
        if (preg_match('/^confirmalerts:([01])$/D',$cmd,$m)) {
            promoReply($uid,$m[1]==='1'?'اعلان خودکار ارتقا برای مشتریان فعال شود؟':'ارسال اعلان متوقف شود؟',
                [[$button('تأیید','alerts:'.$m[1]),$button('لغو','club')]]);
            return;
        }
        if (preg_match('/^alerts:([01])$/D',$cmd,$m)) {
            clubSetAlerts($db,$uid,$m[1]);
            promoClubMenu($db,$uid,'club');
            return;
        }
        if ($data==='' && str_starts_with($text,'/promo new ')) {
            $fields=['title','kind','percent','minimum','days','weekdays','start','end','product','panel','customer','priority','cap','floor','daily','budget','uses','notify'];
            $values=array_map('trim',explode('|',substr($text,11)));
            if (count($values)<3 || count($values)>count($fields)) throw new InvalidArgumentException();
            $input=array_combine(array_slice($fields,0,count($values)),$values);
            promoChange($db,$uid,'create',$input);
            $msg.="پیش‌نویس ذخیره شد · paused\n";
        } elseif ($data==='' && str_starts_with($text,'/promo test ')) {
            $v=array_map('trim',explode('|',substr($text,12)));
            if (count($v)<4) throw new InvalidArgumentException();
            $msg.=promoResult(promoPreview($db,['uid'=>$v[0],'sku'=>$v[1],'server'=>$v[2],'operation'=>$v[3],
                'campaign'=>$v[4]??null,'at'=>$v[5]??'']))."\n";
        } elseif (preg_match('/^promo:(enable|pause):([a-f0-9]{12})$/D',$data,$m)) {
            promoChange($db,$uid,$m[1],['campaign'=>$m[2]]);
        } elseif (preg_match('/^promo:(list|active|paused|budgets):(\d{1,5})$/D',$data,$m)) {
            $filter=$m[1];
            $page=(int)$m[2];
        }
        $rules=array_reverse(promoRules($db),true);
        if (in_array($filter,['active','paused'],true)) $rules=array_filter($rules,fn($r)=>$r['enabled']===($filter==='active'));
        if ($cmd==='stats') {
            $revenue=$granted=$held=0;
            foreach ($rules as $id=>$r) {
                $stats=promoStats($db,$id,'',promoDay(time())->format('Y-m-d'));
                $revenue+=$stats['revenue'];
                $granted+=$stats['granted'];
                $held+=$stats['spent']-$stats['granted'];
            }
            $msg.='فروش '.number_format($revenue).' · تخفیف '.number_format($granted).' · رزرو '.number_format($held)." تومان\n";
        }
        if ($data==='promo:help') {
            $msg.="ساخت پیش‌نویس · پس از درصد، همه ستون‌ها اختیاری‌اند. مبالغ تومان و زمان تهران\n".
                "/promo new title|kind|percent|minimum|days|weekdays|start|end|product|panel|customer|priority|cap|floor|daily|budget|uses|notify\nnotify=1 · یک پیام به هر مشتری غیرفعال\n".
                "all · buy · renew · first · loyal · inactive\n".
                "/promo new Thursday-Friday|all|10|0|0|45\n/promo new Bronze|loyal|3|3\n/promo new Return|inactive|10|0|30\n".
                "شبیه‌سازی · شناسه کاربر، محصول، سرور، خرید یا تمدید، شناسه پیش‌نویس و زمان اختیاری\n".
                "/promo test uid|product|panel|buy|draftID|1405/10/01 12:00";
            $rows[] = [$button('بازگشت','list:0')];
        } else {
            $rows[] = [$button('📊 آمار','stats'),$button('🏆 سطوح و کاربران','club')];
            $rows[] = [$button('➕ ساخت کمپین','new'),$button('🧮 شبیه‌سازی','preview')];
            $rows[] = [$button('فعال','active:0'),$button('متوقف','paused:0'),$button('بودجه','budgets:0')];
            foreach (array_slice($rules,5*$page,5,true) as $id=>$r) {
                $msg.="\n".$id." · ".promoSummary($db,(string)$id,$r)."\n";
                if ($filter==='budgets') {
                    $msg.='روزانه '.($r['daily']?:'∞').' · کل '.($r['budget']?:'∞')."\n";
                    $rows[]=[$button('💰 '.$r['title'],'budget:'.$id)];
                    continue;
                }
                $rows[] = [$button('🔎 '.$r['title'],'show:'.$id)];
            }
            if (preg_match('/^promo:show:([a-f0-9]{12})$/D',$data,$m) && isset($rules[$m[1]])) {
                $r=$rules[$m[1]];
                $msg.="\n".$r['title']."\n";
                foreach (['minimum'=>'حداقل خرید','days'=>'روز غیرفعال','weekdays'=>'روزها','start'=>'شروع','end'=>'پایان',
                    'panel'=>'سرور','product'=>'محصول','customer'=>'کاربر','cap'=>'سقف سفارش','floor'=>'کف قیمت',
                    'daily'=>'بودجه روزانه','budget'=>'بودجه کل','uses'=>'تعداد مجاز','priority'=>'اولویت'] as $key=>$label) {
                    if ($r[$key]!=='' && $r[$key]!==0) $msg.=$label.' · '.$r[$key]."\n";
                }
                if ($r['notify']) $msg.="🔔 پیام بازگشت فعال است\n";
                $rows[]=[$button('مدیریت بودجه','budget:'.$m[1])];
                $rows[] = [$button($r['enabled']?'⏸ توقف':'✅ فعال‌سازی',($r['enabled']?'pause:':'enable:').$m[1])];
            }
            if ($page) $rows[] = [$button('قبلی',$filter.':'.($page-1))];
            if (count($rules)>5*($page+1)) $rows[] = [$button('بعدی',$filter.':'.($page+1))];
            $rows[] = [$button('ساخت کمپین و شبیه‌سازی','help'),$button('تازه‌سازی','list:0')];
        }
    } catch (Throwable $e) {
        $rows[] = [$button('بازگشت','list:0')];
        $msg="ورودی یا عملیات نامعتبر / Unable to apply request";
        $rows[] = [$button('راهنما','help')];
    }
    sendmessage($uid,htmlspecialchars($msg,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),json_encode(['inline_keyboard'=>$rows]),'HTML');
}
