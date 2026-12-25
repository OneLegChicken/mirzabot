<?php
panelRequire('owner');
$picker=static function($name,$kind,$required) use ($t) {
    $label=match($kind) {
        'user'=>$t('کاربر · نام یا آیدی','Customer · name or ID'),
        'server'=>$t('سرور','Server'),
        'product'=>$t('محصول','Product')
    }; ?>
    <div data-picker="<?= $kind ?>">
        <label><?= $label ?><input class="input" type="search" autocomplete="off" placeholder="<?= $t('جست‌وجو…','Search…') ?>"></label>
        <select class="input" aria-label="<?= $label ?>" name="<?= $name ?>" <?= $required?'required':'' ?>>
            <option value=""><?= $required?$t('انتخاب کنید','Select…'):$t('همه','All') ?></option>
        </select>
        <small aria-live="polite"></small>
    </div>
<?php };
$report=clubReport($pdo,(string)$owner);
$alerts=clubAlerts($pdo);
$members=static function($rows) use ($h,$t) { ?>
    <div style="max-height:290px;overflow:auto">
    <?php foreach ($rows as $m): ?>
        <p><a href="user.php?id=<?= rawurlencode($m['id']) ?>"><bdi><?= $h($m['label']) ?> · <?= $h($m['id']) ?></bdi></a>
        · <?= $m['count'] ?> <?= $t('خرید و تمدید','orders') ?>
        <?php if ($m['next']): ?> · <?= $m['left'] ?> → <?= $h($m['next']['title']) ?><?php endif ?></p>
    <?php endforeach ?>
    </div>
<?php }; ?>
<section data-club lang="<?= $t('fa','en') ?>">
<h3><?= $t('باشگاه مشتریان','Customer club') ?></h3>
<p><?= $t('حساب‌های فعال به جز مالک · فقط بالاترین سطح عمومی دائمی هر نفر. برآورد هزینه با نرخ فعلی روی مبالغ ثبت‌شده ۳۰ روز اخیر، پیش از سقف‌ها و سایر تخفیف‌ها.','Active accounts excluding the owner, grouped by highest standing store-wide tier. Estimate uses current rates on recorded prices from the past 30 days before caps and competing offers.') ?></p>
<div style="<?= $grid ?>">
<?php foreach ($report['groups'] as $group): ?>
<details class="card" style="padding:14px">
<summary style="cursor:pointer"><strong><?= $h($group['tier']['title']) ?> · <?= $group['tier']['percent'] ?>%</strong>
<br><?= count($group['members']) ?> <?= $t('نفر','members') ?>
<br><?= $t('برآورد','Estimate') ?> · <?= number_format($group['estimate']) ?> <?= $t('تومان','toman') ?></summary>
<?php $members($group['members']) ?>
</details>
<?php endforeach ?>
</div>
<details><summary><?= $t('یک خرید تا سطح بعدی','One order from the next tier') ?> · <?= count($report['near']) ?></summary>
<?php $members($report['near']) ?></details>
<details><summary><?= $t('اعلان ارتقای سطح در تلگرام','Telegram tier-up alerts') ?> · <?= $alerts?$t('روشن','On'):$t('خاموش','Off') ?></summary>
<p><?= $t('برای ارتقاهای آینده پس از اولین بررسی زمان‌بندی‌شده','For future advances after the first scheduled check') ?></p>
<form method="post" style="<?= $grid ?>">
<?php $auth() ?>
<input type="hidden" name="alerts" value="<?= $alerts?'0':'1' ?>">
<button class="btn btn-primary" name="op" value="alerts"><?= $alerts?$t('توقف','Disable'):$t('فعال‌سازی','Enable') ?></button>
</form></details>
</section>
<script defer src="js/promotions.js?v=<?= filemtime(__DIR__.'/../js/promotions.js') ?>"></script>
