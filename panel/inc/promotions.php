<?php
panelRequire('owner');
$rules=promoRules($pdo);
$h=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$t=static fn($fa,$en)=>$panelLang==='fa'?$fa:$en;
$auth=static function() use ($factor,$h,$t) { ?>
    <input type="hidden" name="_csrf" value="<?= $h(csrf_token()) ?>">
    <input type="hidden" name="action" value="promotion">
    <label><?= $t('رمز فعلی','Current password') ?>
        <input class="input" type="password" name="current_password" autocomplete="current-password" required></label>
    <?php if ($factor): ?><label><?= $t('کد تأیید','Authenticator code') ?>
        <input class="input" name="code" autocomplete="one-time-code" required></label><?php endif ?>
<?php };
$grid='display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr))';
$fields=[
    'title'=>['عنوان','Name'],'percent'=>['درصد','Percent'],'priority'=>['اولویت در تساوی','Tie priority'],
    'minimum'=>['تعداد خرید وفاداری','Loyalty purchases'],'days'=>['روز از آخرین خرید','Days since purchase'],
    'weekdays'=>['روزها · پنجشنبه و جمعه 45','Weekdays · Thu/Fri 45'],
    'start'=>['شروع شمسی','Jalali start'],'end'=>['پایان شمسی','Jalali end'],
    'product'=>['کد محصول','Product code'],'panel'=>['کد سرور','Server code'],'customer'=>['شناسه تلگرام','Telegram ID'],
    'floor'=>['کف قیمت فروش','Minimum sale price'],'cap'=>['سقف تخفیف هر سفارش','Order discount cap'],
    'daily'=>['بودجه روزانه','Daily budget'],'budget'=>['بودجه کل','Total budget'],'uses'=>['دفعات برای هر نفر','Uses per customer']
];
?>
<div class="card"><div class="card-body" style="display:grid;gap:18px">
<h2 class="card-title"><?= $t('کمپین‌ها و وفاداری','Campaigns & loyalty') ?></h2>
<p><?= $t('فقط بیشترین تخفیف معتبر اعمال می‌شود. مبالغ به تومان و زمان به وقت تهران است. کمپین جدید متوقف است.','The best eligible discount wins. Amounts in toman, Tehran time. New campaigns start paused.') ?></p>
<details><summary><?= $t('ساخت کمپین','Create campaign') ?></summary>
<p><?= $t('شنبه 6، یکشنبه 0 تا جمعه 5. خالی یعنی همه. سقف صفر یعنی بدون محدودیت. زمان پایان شامل کمپین نیست.','Sunday 0 through Saturday 6. Leave targets or dates blank for unrestricted access. Zero caps mean unlimited. End is exclusive.') ?></p>
<p><?= $t('نمونه سطوح وفاداری · برنز ۳ خرید ۳٪، نقره ۵ خرید ۵٪، طلا ۱۰ خرید ۸٪، الماس ۲۰ خرید ۱۲٪','Suggested tiers · Bronze 3/3%, Silver 5/5%, Gold 10/8%, Diamond 20/12%') ?></p>
<form method="post" style="<?= $grid ?>">
<label><?= $t('نوع','Type') ?><select class="input" name="kind">
<?php foreach (['all'=>'همه','buy'=>'خرید','renew'=>'تمدید','first'=>'خرید اول','loyal'=>'وفاداری','inactive'=>'غیرفعال'] as $key=>$label): ?>
<option value="<?= $key ?>"><?= $t($label,$key) ?></option><?php endforeach ?></select></label>
<?php foreach ($fields as $key=>$labels):
$num=in_array($key,['percent','minimum','priority','days','floor','cap','daily','budget','uses'],true); ?>
<label><?= $t(...$labels) ?><input class="input" name="<?= $key ?>"
    <?= $num?'type="number" min="0" required value="'.($key==='percent'?'':0).'"':'' ?>
    <?= $key==='title'?'required maxlength="48"':'' ?>
    <?= in_array($key,['start','end'])?'dir="ltr" placeholder="1405/10/01 15:00"':'' ?>></label>
<?php endforeach ?>
<label><input type="checkbox" name="notify" value="1"> <?= $t('غیرفعال‌ها · یک پیام تلگرام برای هر کاربر واجد شرایط','Inactive only · send one Telegram offer per eligible customer') ?></label>
<?php $auth() ?>
<button class="btn btn-primary" name="op" value="create"><?= $t('ذخیره پیش‌نویس','Save draft') ?></button>
</form></details>
<details open><summary><?= $t('شبیه‌سازی قیمت بدون ثبت سفارش','Price simulator · no order created') ?></summary>
<form method="post" style="<?= $grid ?>">
<input type="hidden" name="_csrf" value="<?= $h(csrf_token()) ?>">
<input type="hidden" name="action" value="promo_preview">
<?php foreach (['uid'=>'customer','sku'=>'product','server'=>'panel','at'=>'start'] as $key=>$field): ?>
<label><?= $key==='at'?$t('زمان اختیاری شمسی','Optional Jalali time'):$t(...$fields[$field]) ?>
<input class="input" name="<?= $key ?>" <?= $key==='at'?'placeholder="1405/10/01 15:00"':'required' ?>></label>
<?php endforeach ?>
<label><?= $t('عملیات','Order') ?><select class="input" name="operation"><option value="buy"><?= $t('خرید','Purchase') ?></option><option value="renew"><?= $t('تمدید','Renew') ?></option></select></label>
<label><?= $t('افزودن پیش‌نویس','Include draft') ?><select class="input" name="campaign"><option value="">—</option>
<?php foreach ($rules as $id=>$r): if (!$r['enabled']): ?><option value="<?= $h($id) ?>"><?= $h($r['title']) ?></option><?php endif; endforeach ?>
</select></label><button class="btn btn-primary"><?= $t('محاسبه','Preview') ?></button>
</form>
<?php if (isset($previewResult)): ?><p role="status"><?= $h($previewResult) ?></p><?php endif ?>
</details>
<?php foreach (array_reverse($rules,true) as $id=>$r): ?>
<details>
<summary><?= nl2br($h(promoSummary($pdo,(string)$id,$r))) ?></summary>
<div style="<?= $grid ?>"><?php foreach ($fields as $key=>$labels): ?>
<span><?= $t(...$labels) ?> · <b><?= $h($r[$key]===''?'—':$r[$key]) ?></b></span>
<?php endforeach ?></div>
<?php if ($r['notify']): ?><p>🔔 <?= $t('ارسال پیام فعال است','Telegram outreach enabled') ?></p><?php endif ?>
<form method="post" style="<?= $grid ?>">
<input type="hidden" name="campaign" value="<?= $h($id) ?>">
<?php $auth() ?>
<button class="btn btn-primary" name="op" value="<?= $r['enabled']?'pause':'enable' ?>"><?= $r['enabled']?$t('توقف','Pause'):$t('فعال‌سازی','Enable') ?></button>
</form></details>
<?php endforeach ?>
</div></div>
