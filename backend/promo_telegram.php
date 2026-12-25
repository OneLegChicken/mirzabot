<?php
function promoTelegram(PDO $db,string $uid,string $data,string $text): void
{
    $rows=[];
    $msg="🎁 کمپین‌ها / Promotions\n";
    $button=static fn($label,$cmd)=>['text'=>$label,'callback_data'=>'promo:'.$cmd];
    $page=0;
    try {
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
        } elseif (preg_match('/^promo:list:(\d{1,5})$/D',$data,$m)) {
            $page=(int)$m[1];
        }
        $rules=array_reverse(promoRules($db),true);
        if ($data==='promo:help') {
            $msg.="ساخت پیش‌نویس · پس از درصد، همه ستون‌ها اختیاری‌اند. مبالغ تومان و زمان تهران\n".
                "/promo new title|kind|percent|minimum|days|weekdays|start|end|product|panel|customer|priority|cap|floor|daily|budget|uses|notify\nnotify=1 · یک پیام به هر مشتری غیرفعال\n".
                "all · buy · renew · first · loyal · inactive\n".
                "/promo new Thursday-Friday|all|10|0|0|45\n/promo new Bronze|loyal|3|3\n/promo new Return|inactive|10|0|30\n".
                "شبیه‌سازی · شناسه کاربر، محصول، سرور، خرید یا تمدید، شناسه پیش‌نویس و زمان اختیاری\n".
                "/promo test uid|product|panel|buy|draftID|1405/10/01 12:00";
            $rows[] = [$button('بازگشت','list:0')];
        } else {
            foreach (array_slice($rules,5*$page,5,true) as $id=>$r) {
                $msg.="\n".$id." · ".promoSummary($db,(string)$id,$r)."\n";
                $rows[] = [$button('🔎 '.$r['title'],'show:'.$id)];
            }
            if (preg_match('/^promo:show:([a-f0-9]{12})$/D',$data,$m) && isset($rules[$m[1]])) {
                $r=$rules[$m[1]];
                $msg.="\n".$r['title']."\n".json_encode($r,JSON_UNESCAPED_UNICODE);
                $rows[] = [$button($r['enabled']?'⏸ توقف':'✅ فعال‌سازی',($r['enabled']?'pause:':'enable:').$m[1])];
            }
            if ($page) $rows[] = [$button('قبلی','list:'.($page-1))];
            if (count($rules)>5*($page+1)) $rows[] = [$button('بعدی','list:'.($page+1))];
            $rows[] = [$button('ساخت کمپین و شبیه‌سازی','help'),$button('تازه‌سازی','list:0')];
        }
    } catch (Throwable $e) {
        $msg="ورودی یا عملیات نامعتبر / Unable to apply request";
        $rows[] = [$button('راهنما','help')];
    }
    sendmessage($uid,htmlspecialchars($msg,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),json_encode(['inline_keyboard'=>$rows]),'HTML');
}
