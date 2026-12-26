<?php
panelRequire('owner');
$mode=dashboardPolicy($pdo);
$t=static fn($fa,$en)=>$panelLang==='fa'?$fa:$en;
$options=[
    'classic'=>[$t('کلاسیک','Classic'),$t('چیدمان فعلی دکمه‌ها برای همه','Use the existing keyboard for everyone.')],
    'modern'=>[$t('مدرن','Modern'),$t('موجودی، سطح وفاداری و دکمه‌های گروه‌بندی‌شده','Show wallet, loyalty tier and grouped actions in one message.')],
    'choice'=>[$t('انتخاب کاربر','Customer choice'),$t('شروع با نمای مدرن و ذخیرهٔ انتخاب هر کاربر','Start in Modern and remember each customer’s selection.')],
];
?>
<section class="card fade-up">
    <div class="card-head"><h3><?= $t('منوی تلگرام','Telegram menu') ?> · <?= $options[$mode][0] ?></h3></div>
    <form method="post" class="card-body" style="display:grid;gap:18px">
        <?php if (isset($_SESSION['dashboard_saved'])): ?>
        <p role="status"><?= $_SESSION['dashboard_saved']?$t('ذخیره شد','Saved'):$t('ذخیره نشد. رمز و کد را بررسی کنید.','Could not save. Check your password and verification code.') ?></p>
        <?php unset($_SESSION['dashboard_saved']); endif ?>
        <input type="hidden" name="action" value="dashboard_mode">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <div style="display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(min(100%,215px),1fr))">
        <?php foreach ($options as $key=>[$title,$hint]): ?>
            <label style="padding:18px;border:1px solid var(<?= $mode===$key?'--ac':'--bd' ?>);border-radius:12px;cursor:pointer">
                <input type="radio" name="mode" value="<?= $key ?>" <?= $mode===$key?'checked':'' ?> required>
                <strong><?= $title ?></strong>
                <p style="margin-top:10px;color:var(--mute)"><?= $hint ?></p>
            </label>
        <?php endforeach ?>
        </div>
        <p><?= $t('تغییر در بازگشت به منوی اصلی اعمال می‌شود. در حالت انتخاب کاربر از این دستورها استفاده کنید.','Applies on the next visit to the main menu. In Customer choice mode, switch with') ?>
            <bdi dir="ltr">/modern · /classic</bdi></p>
        <label><?= $t('رمز فعلی','Current password') ?>
            <input type="password" class="input" name="current_password" required autocomplete="current-password"></label>
        <?php if ($factor): ?><label><?= $t('کد تأیید','Authenticator code') ?>
            <input class="input" name="code" required autocomplete="one-time-code"></label><?php endif ?>
        <button class="btn btn-primary" type="submit"><?= $t('ذخیره نمای منو','Save menu mode') ?></button>
    </form>
</section>
