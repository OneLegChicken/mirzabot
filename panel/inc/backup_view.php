<?php
$copy = [
    'latest' => ['Last scheduled run', 'آخرین اجرای زمان‌بندی‌شده', 'Последний запуск по расписанию', '最近一次计划任务'],
    'unknown' => ['No run recorded. Check cron and the report chat.', 'اجرایی ثبت نشده است. کرون و چت گزارش را بررسی کنید.', 'Нет данных. Проверьте cron и чат отчётов.', '暂无记录。请检查 cron 和报告聊天。'],
    'delivered' => ['Delivered to Telegram', 'به تلگرام ارسال شد', 'Доставлено в Telegram', '已发送至 Telegram'],
    'failed' => ['Database backup failed. Check the cron log.', 'پشتیبان‌گیری پایگاه داده ناموفق بود. گزارش کرون را بررسی کنید.', 'Ошибка копии базы. Проверьте журнал cron.', '数据库备份失败。请检查 cron 日志。'],
    'partial' => ['Database delivered. Some agent backups failed.', 'پایگاه داده ارسال شد. برخی پشتیبان‌های نمایندگان ناموفق بودند.', 'База доставлена. Ошибка копирования части агентов.', '数据库已发送，部分代理备份失败。'],
    'missingChat' => ['Set the Telegram report chat.', 'چت گزارش تلگرام را تنظیم کنید.', 'Укажите чат отчётов Telegram.', '请设置 Telegram 报告聊天。'],
    'missingKey' => ['Set a public key.', 'کلید عمومی را تنظیم کنید.', 'Задайте открытый ключ.', '请设置公钥。'],
    'active' => ['Current public key', 'کلید عمومی فعلی', 'Текущий открытый ключ', '当前公钥'],
    'fallback' => ['Server recipient file', 'فایل گیرندگان سرور', 'Файл получателей на сервере', '服务器接收者文件'],
    'manual' => ['Use an existing public key', 'استفاده از کلید عمومی موجود', 'Использовать существующий ключ', '使用已有公钥'],
    'verify' => ['Select the downloaded file to check it locally. It stays on this device.', 'برای بررسی محلی فایل دانلودشده را انتخاب کنید. فایل از دستگاه خارج نمی‌شود.', 'Выберите скачанный файл для локальной проверки. Он останется на устройстве.', '选择下载的文件进行本地检查。文件不会上传。'],
    'match' => ['File matches. Store it privately before saving.', 'فایل مطابقت دارد. آن را در جای امن نگه دارید.', 'Файл совпадает. Сохраните его в безопасном месте.', '文件匹配。请妥善保管。'],
    'wrong' => ['Select the file from the most recent download and try again.', 'فایل آخرین دانلود را انتخاب و دوباره تلاش کنید.', 'Выберите последний скачанный файл и повторите попытку.', '请选择最近下载的文件重试。'],
    'restore' => ['Test recovery', 'آزمایش بازیابی', 'Проверка восстановления', '测试恢复'],
    'steps' => ['In a private folder, replace the example filename with the Telegram backup. Import the decrypted SQL into a separate test database and check the data. Remove temporary SQL files.', 'در پوشه‌ای خصوصی نام نمونه را با نام پشتیبان تلگرام عوض کنید. SQL رمزگشایی‌شده را در پایگاه داده آزمایشی جداگانه وارد و بررسی کنید. فایل موقت را حذف کنید.', 'В приватной папке подставьте имя копии из Telegram. Импортируйте SQL в отдельную тестовую базу, проверьте данные и удалите временный файл.', '在私密目录中将示例文件名替换为 Telegram 备份文件名。将解密后的 SQL 导入独立测试数据库，核对数据并删除临时文件。'],
];
$t = static fn($key) => htmlspecialchars($copy[$key][$localeIndex] ?? $backupLabels[$key]);
$recipient = configuredBackupRecipient();
$hasKey = backupEncryptionRecipient() !== [];
$run = json_decode((string) config_get('backup', 'delivery'), true);
$state = $run['state'] ?? '';
$known = in_array($state, ['delivered', 'failed', 'partial', 'missingKey', 'missingChat'], true)
    && is_int($run['time'] ?? null);
?>
<div class="card fade-up" style="overflow-wrap:anywhere">
    <div class="card-head"><div class="card-title"><?= $t('title') ?></div></div>
    <div class="card-body" style="display:grid;gap:12px">
        <strong><?= $t('latest') ?></strong>
        <div>
            <?= $t($known ? $state : 'unknown') ?>
            <?php if ($known): ?><bdi><?= gmdate('Y-m-d H:i:s', $run['time']) ?> UTC</bdi><?php endif ?>
        </div>
        <strong><?= $t('active') ?></strong>
        <bdi><?= $recipient !== '' ? htmlspecialchars($recipient) : $t($hasKey ? 'fallback' : 'missingKey') ?></bdi>
        <?php if ($hasKey): ?><p style="color:var(--warn)"><?= $t('rotation') ?></p><?php endif ?>
        <hr style="border:0;border-top:1px solid var(--bd)">
        <p><?= $t('description') ?></p>
        <div style="display:flex;flex-wrap:wrap;gap:8px">
            <span hidden><button type="button" class="btn btn-ghost" id="generate-backup-key"
                style="white-space:normal;height:auto" data-error="<?= $t('browserError') ?>"><?= $t('generate') ?></button></span>
            <span hidden><button type="button" class="btn btn-ghost" id="manual-key"><?= $t('manual') ?></button></span>
        </div>
        <div id="verification" hidden>
            <label for="verify-key"><?= $t('verify') ?></label>
            <input id="verify-key" type="file" style="display:block;width:100%;margin-top:10px"
                data-match="<?= $t('match') ?>" data-wrong="<?= $t('wrong') ?>">
        </div>
        <div id="backup-key-status" role="status"></div>
        <form method="post" id="backup-form" style="display:grid;gap:12px;min-width:0">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_backup_recipient">
            <label for="backup-recipient"><?= $t('publicKey') ?></label>
            <code dir="ltr" id="existing-key-help">age-keygen -y mirza-backup.key</code>
            <input type="text" id="backup-recipient" class="input" name="recipient" dir="ltr" required maxlength="62"
                pattern="age1[a-z0-9]{58}" placeholder="age1…" autocomplete="off" spellcheck="false">
            <label><input type="checkbox" name="saved_key" value="1" required> <?= $t('confirm') ?></label>
            <div><button type="submit" class="btn btn-primary"><?= $t('save') ?></button></div>
        </form>
        <hr style="border:0;border-top:1px solid var(--bd)">
        <strong><?= $t('restore') ?></strong>
        <p><?= $t('steps') ?></p>
        <code dir="ltr">age --decrypt --identity mirza-backup.key --output restore.sql mirza_backup_example.sql.age</code>
    </div>
</div>
<script type="module" src="js/backup-settings.js?v=<?= filemtime(__DIR__ . '/../js/backup-settings.js') ?>"></script>
