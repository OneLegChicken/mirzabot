<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth('self');
require __DIR__ . '/inc/security_actions.php';

if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($_POST['action']??'', ['promo_options','promo_quote'],true)) {
    panelRequire('owner');
    csrf_check_post();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $data=$_POST['action']==='promo_options'
            ? promoOptions($pdo,$_POST['kind']??'',$_POST['q']??'',$_POST['uid']??'',$_POST['server']??'')
            : ['price'=>promoResult(promoPreview($pdo,$_POST))];
        echo json_encode($data,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        http_response_code(422);
        echo '{"error":true}';
    }
    exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='dashboard_mode') {
    panelRequire('owner');
    csrf_check_post();
    $admin=db_fetch($pdo,'SELECT password FROM admin WHERE id_admin=?',[$owner]);
    $saved=false;
    try {
        if (is_string($_POST['current_password']??null) && check_login_rate($_SERVER['REMOTE_ADDR']??'0.0.0.0')
            && password_verify($_POST['current_password'],$admin['password']) && panelVerify($pdo,$factor,panelCode(),false)) {
            dashboardSetPolicy($pdo,(string)$owner,(string)$owner,$_POST['mode']??'');
            $saved=true;
        }
    } catch (Throwable $e) {
        error_log('Dashboard policy update failed');
    }
    if (!$saved) panelAudit('dashboard.mode','denied');
    $_SESSION['dashboard_saved']=$saved;
    header('Location: settings.php?tab=dashboard');
    exit;
}
$tab = $_GET['tab'] ?? 'appearance';
if (in_array($tab, ['permissions', 'audit', 'system', 'receipts', 'promotions', 'dashboard', 'backups'], true)) panelRequire('owner');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'permissions') {
    panelSavePermissions();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['receipt_policy','receipt_action'], true)) {
    panelRequire('owner');
    csrf_check_post();
    require_once dirname(__DIR__) . '/backend/card_telegram.php';
    $labels = cardLabels($panelLang === 'fa');
    $admin = db_fetch($pdo, 'SELECT password FROM admin WHERE id_admin=?', [$owner]);
    $password = $_POST['current_password'] ?? null;
    $ok = false;
    if (!is_string($password) || !check_login_rate($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0')
        || !password_verify($password, $admin['password']) || !panelVerify($pdo, $factor, panelCode(), false)) {
        panelAudit('receipt.access', 'denied');
        flash('error', $securityText['failed']);
    } else {
        if ($_POST['action'] === 'receipt_policy') {
            $ok = cardSavePolicy($pdo, $_POST, $owner);
        } elseif (is_string($_POST['decision'] ?? null) && is_string($_POST['receipt'] ?? null)
            && ctype_digit($_POST['receipt']) && ($_POST['confirm'] ?? null) === '1') {
            $ok = cardReview($pdo, (int)$_POST['receipt'], $_POST['decision'], $owner, 'cardSuspendInvoice');
        }
        flash($ok ? 'success':'error', $labels[$ok ? 'saved':'failed']);
    }
    $state = in_array($_POST['state'] ?? '', ['pending','verified','fraud'],true) ? $_POST['state'] : 'pending';
    header('Location: settings.php?tab=receipts&state=' . $state);
    exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($_POST['action']??'', ['promotion','promo_preview'],true)) {
    panelRequire('owner');
    csrf_check_post();
    $tab='promotions';
    if ($_POST['action']==='promo_preview') {
        try {
            $previewResult=promoResult(promoPreview($pdo,$_POST));
        } catch (Throwable $e) {
            $previewResult='کاربر، محصول، سرور یا زمان نامعتبر است / Check customer, product, panel and time';
        }
    } else {
        $admin=db_fetch($pdo,'SELECT password FROM admin WHERE id_admin=?',[$owner]);
        try {
            if (!is_string($_POST['current_password']??null) || !check_login_rate($_SERVER['REMOTE_ADDR']??'0.0.0.0')
                || !password_verify($_POST['current_password'],$admin['password']) || !panelVerify($pdo,$factor,panelCode(),false)) {
                throw new RuntimeException('credentials');
            }
            if (($_POST['op']??'')==='alerts') clubSetAlerts($pdo,(string)$owner,$_POST['alerts']??'');
            else promoChange($pdo,(string)$owner,$_POST['op']??'',$_POST);
            flash('success','ذخیره شد / Saved');
        } catch (Throwable $e) {
            panelAudit('promotion.change','denied');
            flash('error','اطلاعات یا تأیید هویت نامعتبر / Check fields and credentials');
        }
        header('Location: settings.php?tab=promotions');
        exit;
    }
}
$backupLabels = $textbotlang['panel']['backupSettings'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_backup_recipient') {
    panelRequire('owner');
    $token = $_POST['_csrf'] ?? '';
    if (!is_string($token) || $token === '' || !csrf_check_value($token)) {
        http_response_code(403);
        exit($textbotlang['panel']['configInvalidRequest']);
    }
    require_once __DIR__ . '/../backup_support.php';
    $recipient = is_string($_POST['recipient'] ?? null) ? trim($_POST['recipient']) : '';
    if (!backupRecipientIsValid($recipient) || ($_POST['saved_key'] ?? '') !== '1') {
        flash('error', $backupLabels['invalid']);
    } else {
        config_set('backup', 'age_recipient', $recipient);
        panelAudit('backup.recipient');
        flash('success', $backupLabels['saved']);
    }
    header('Location: settings.php?tab=backups');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_password') {
    csrf_check_post();
    $cur = $_POST['current_password'] ?? '';
    $new = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    if (!is_string($cur) || !is_string($new) || !is_string($confirm)) {
        http_response_code(400);
        exit;
    }
    $admin = db_fetch($pdo, "SELECT * FROM admin WHERE id_admin = ?", [$owner]);
    $storedPassword = (string) ($admin['password'] ?? '');
    $storedIsHash = str_starts_with($storedPassword, '$2') || str_starts_with($storedPassword, '$argon2');
    $valid = $storedIsHash ? password_verify($cur, $storedPassword) : hash_equals($storedPassword, $cur);

    if (!$valid) {
        panelAudit('password.change', 'denied');
        flash('error', $textbotlang['panel']['settingsCurrentPasswordWrong']);
    } elseif ($new !== $confirm) {
        flash('error', $textbotlang['panel']['settingsNewPasswordMismatch']);
    } elseif (strlen($new) < 6) {
        flash('error', $textbotlang['panel']['settingsPasswordMinLength']);
    } else {
        db_query($pdo, 'UPDATE admin SET password=? WHERE id_admin=?',
            [password_hash($new, PASSWORD_BCRYPT, ['cost' => 12]), $owner]);
        panelAudit('password.change');
        panelSignOutAll($pdo, $owner);
    }
    header('Location: settings.php?tab=security');
    exit;
}

$themes = [
    'navy' => ['name' => $textbotlang['panel']['settingsThemeBlueSea'], 'desc' => $textbotlang['panel']['settingsThemeBlueSeaDesc'], 'c' => ['#0F172A', '#1E293B', '#06B6D4', '#22C55E'], 'dark' => true],
    'purple' => ['name' => $textbotlang['panel']['settingsThemeDreamPurple'], 'desc' => $textbotlang['panel']['settingsThemeDreamPurpleDesc'], 'c' => ['#180D2E', '#231545', '#A855F7', '#F43F5E'], 'dark' => true],
    'emerald' => ['name' => $textbotlang['panel']['settingsThemeEmeraldGreen'], 'desc' => $textbotlang['panel']['settingsThemeEmeraldGreenDesc'], 'c' => ['#0A1F1C', '#132E2A', '#10B981', '#84CC16'], 'dark' => true],
    'sunset' => ['name' => $textbotlang['panel']['settingsThemeWarmSunset'], 'desc' => $textbotlang['panel']['settingsThemeWarmSunsetDesc'], 'c' => ['#1A0D0D', '#2A1615', '#F97316', '#FBBF24'], 'dark' => true],
    'slate' => ['name' => $textbotlang['panel']['settingsThemeBlack'], 'desc' => $textbotlang['panel']['settingsThemeBlackDesc'], 'c' => ['#080808', '#141414', '#E2E8F0', '#22C55E'], 'dark' => true],
    'light' => ['name' => $textbotlang['panel']['settingsThemeLightWhite'], 'desc' => $textbotlang['panel']['settingsThemeLightWhiteDesc'], 'c' => ['#F1F5F9', '#FFFFFF', '#0891B2', '#16A34A'], 'dark' => false],
    'linen' => ['name' => $textbotlang['panel']['settingsThemeCreamPaper'], 'desc' => $textbotlang['panel']['settingsThemeCreamPaperDesc'], 'c' => ['#FAF7F2', '#FFFFFF', '#B87333', '#5D7C4A'], 'dark' => false],
    'mint' => ['name' => $textbotlang['panel']['settingsThemeMintGreen'], 'desc' => $textbotlang['panel']['settingsThemeMintGreenDesc'], 'c' => ['#F0FDF4', '#FFFFFF', '#166534', '#1D4ED8'], 'dark' => false],
    'lavender' => ['name' => $textbotlang['panel']['settingsThemeLavender'], 'desc' => $textbotlang['panel']['settingsThemeLavenderDesc'], 'c' => ['#FAF5FF', '#FFFFFF', '#6D28D9', '#15803D'], 'dark' => false],
];

$tabs = [
    'appearance' => ['icon' => 'settings', 'label' => $textbotlang['panel']['settingsTabAppearance']],
    'security' => ['icon' => 'block', 'label' => $textbotlang['panel']['settingsTabSecurity']],

];
if (panelOwner()) {
    $tabs['dashboard']=['icon'=>'settings','label'=>$panelLang==='fa'?'منوی تلگرام':'Telegram menu'];
    $tabs['promotions'] = ['icon'=>'settings','label'=>$panelLang==='fa'?'کمپین‌ها و وفاداری':'Promotions'];
    $tabs['receipts'] = ['icon' => 'settings', 'label' => $panelLang === 'fa' ? 'بررسی رسیدها' : 'Receipt review'];
    $tabs['permissions'] = ['icon' => 'users', 'label' => $accessText['permissions']];
    $tabs['audit'] = ['icon' => 'dashboard', 'label' => $accessText['audit']];
    $tabs['system'] = ['icon' => 'dashboard', 'label' => $textbotlang['panel']['settingsTabSystem']];
    $tabs['backups'] = ['icon' => 'settings', 'label' => $backupLabels['title']];
}

$pageTitle = $textbotlang['panel']['settingsTitle'];
$activeNav = 'settings';
$showPageHead = false;
include __DIR__ . '/inc/layout_head.php';
?>

<div style="display:flex;gap:4px;margin-bottom:18px;background:var(--sf);border:1px solid var(--bd);border-radius:10px;padding:5px;overflow-x:auto"
    class="fade-up">
    <?php foreach ($tabs as $key => $tab_data): ?>
        <a href="?tab=<?= $key ?>"
            style="display:flex;align-items:center;gap:6px;padding:8px 14px;border-radius:7px;font-size:.82rem;font-weight:600;white-space:nowrap;flex-shrink:0;transition:all .15s;text-decoration:none;
                  <?= $tab === $key ? 'background:var(--ac);color:var(--btn-ac-text, #fff);box-shadow:0 0 14px var(--acg)' : 'color:var(--mute)' ?>">
            <?= icon($tab_data['icon'], 15) ?>     <?= $tab_data['label'] ?>
        </a>
    <?php endforeach; ?>
</div>

<?php if ($tab === 'dashboard'): require __DIR__.'/inc/dashboard.php'; elseif ($tab === 'appearance'): ?>

    <div class="card fade-up">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['settingsHeading'] ?></div>
                <div class="card-subtitle"><?= $textbotlang['panel']['settingsAppearanceSection'] ?></div>
            </div>
        </div>
        <div class="card-body">
            <div
                style="font-size:.75rem;font-weight:700;color:var(--mute);letter-spacing:.08em;text-transform:uppercase;margin-bottom:10px">
                <?= $textbotlang['panel']['settingsThemeLabel'] ?></div>
            <div class="theme-grid" style="margin-bottom:20px">
                <?php foreach ($themes as $key => $theme):
                    if (!$theme['dark'])
                        continue; ?>
                    <div class="theme-card" data-tk="<?= $key ?>" onclick="pickTheme('<?= $key ?>')">
                        <div class="theme-preview">
                            <?php foreach ($theme['c'] as $color): ?>
                                <div style="background:<?= $color ?>"></div>
                            <?php endforeach; ?>
                        </div>
                        <div class="theme-name"><?= htmlspecialchars($theme['name']) ?></div>
                        <div class="theme-desc"><?= htmlspecialchars($theme['desc']) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div
                style="font-size:.75rem;font-weight:700;color:var(--mute);letter-spacing:.08em;text-transform:uppercase;margin-bottom:10px">
                <?= $textbotlang['panel']['settingsSecuritySection'] ?></div>
            <div class="theme-grid">
                <?php foreach ($themes as $key => $theme):
                    if ($theme['dark'])
                        continue; ?>
                    <div class="theme-card" data-tk="<?= $key ?>" onclick="pickTheme('<?= $key ?>')">
                        <div class="theme-preview" style="border:1px solid var(--bd)">
                            <?php foreach ($theme['c'] as $color): ?>
                                <div style="background:<?= $color ?>"></div>
                            <?php endforeach; ?>
                        </div>
                        <div class="theme-name"><?= htmlspecialchars($theme['name']) ?></div>
                        <div class="theme-desc"><?= htmlspecialchars($theme['desc']) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="card fade-up d1" style="margin-top:14px">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['settingsCurrentPasswordLabel'] ?></div>
            </div>
        </div>
        <div class="card-body" style="display:flex;gap:10px;flex-wrap:wrap">
            <button onclick="setSidebarMode(false)" class="btn btn-ghost" id="modeExpanded"
                style="display:flex;flex-direction:column;align-items:center;gap:8px;padding:14px 20px;flex:1;min-width:120px">
                <svg width="44" height="32" viewBox="0 0 44 32" fill="none">
                    <rect x="0" y="0" width="13" height="32" rx="3" fill="var(--sf3)" />
                    <rect x="2" y="5" width="9" height="2" rx="1" fill="var(--ac)" />
                    <rect x="2" y="10" width="9" height="2" rx="1" fill="var(--bd)" />
                    <rect x="15" y="0" width="29" height="32" rx="3" fill="var(--sf3)" />
                </svg>
                <span style="font-size:.78rem;font-weight:600"><?= $textbotlang['panel']['settingsNewPasswordLabel'] ?></span>
            </button>
            <button onclick="setSidebarMode(true)" class="btn btn-ghost" id="modeCollapsed"
                style="display:flex;flex-direction:column;align-items:center;gap:8px;padding:14px 20px;flex:1;min-width:120px">
                <svg width="44" height="32" viewBox="0 0 44 32" fill="none">
                    <rect x="0" y="0" width="7" height="32" rx="3" fill="var(--sf3)" />
                    <rect x="2" y="5" width="3" height="2" rx="1" fill="var(--ac)" />
                    <rect x="2" y="10" width="3" height="2" rx="1" fill="var(--bd)" />
                    <rect x="9" y="0" width="35" height="32" rx="3" fill="var(--sf3)" />
                </svg>
                <span style="font-size:.78rem;font-weight:600"><?= $textbotlang['panel']['settingsConfirmPasswordLabel'] ?></span>
            </button>
        </div>
    </div>

<?php elseif ($tab === 'permissions' || $tab === 'audit'): ?>
    <?php include __DIR__ . '/inc/access_view.php'; ?>

<?php elseif ($tab === 'security'): ?>
    <?php include __DIR__ . '/inc/security_view.php'; ?>

    <div class="two-col">
        <div class="card fade-up">
            <div class="card-head">
                <div>
                    <div class="card-title"><?= $textbotlang['panel']['settingsChangePasswordBtn'] ?></div>
                    <div class="card-subtitle"><?= $textbotlang['panel']['settingsSystemSection'] ?></div>
                </div>
            </div>
            <form method="POST" class="card-body">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="change_password">
                <div style="display:flex;flex-direction:column;gap:14px">
                    <div class="field">
                        <label><?= $textbotlang['panel']['settingsSaveBtn'] ?></label>
                        <div style="position:relative">
                            <input type="password" name="current_password" id="pw1" class="input" required
                                autocomplete="current-password" style="padding-left:40px">
                            <button type="button" onclick="togglePw('pw1', this)"
                                style="position:absolute;left:10px;top:50%;transform:translateY(-50%);border:none;background:none;color:var(--dim);cursor:pointer">
                                <?= icon('eye', 16) ?>
                            </button>
                        </div>
                    </div>
                    <div class="field">
                        <label><?= $textbotlang['panel']['settingsCurrentPasswordPlaceholder'] ?></label>
                        <div style="position:relative">
                            <input type="password" name="new_password" id="pw2" class="input" minlength="6" required
                                autocomplete="new-password" style="padding-left:40px" oninput="checkPwStr(this.value)">
                            <button type="button" onclick="togglePw('pw2', this)"
                                style="position:absolute;left:10px;top:50%;transform:translateY(-50%);border:none;background:none;color:var(--dim);cursor:pointer">
                                <?= icon('eye', 16) ?>
                            </button>
                        </div>
                        <div style="height:4px;background:var(--sf3);border-radius:99px;margin-top:5px">
                            <div id="pwBar"
                                style="height:100%;width:0;border-radius:99px;transition:all .3s;background:var(--no)">
                            </div>
                        </div>
                        <span id="pwHint" class="field-hint"><?= $textbotlang['panel']['settingsNewPasswordPlaceholder'] ?></span>
                    </div>
                    <div class="field">
                        <label><?= $textbotlang['panel']['settingsConfirmPasswordPlaceholder'] ?></label>
                        <input type="password" name="confirm_password" class="input" required autocomplete="new-password">
                    </div>
                    <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= $textbotlang['panel']['settingsPasswordStrengthLabel'] ?></button>
                </div>
            </form>
        </div>

        <div class="card fade-up d1" style="height:fit-content">
            <div class="card-head">
                <div>
                    <div class="card-title"><?= $textbotlang['panel']['settingsLogoutBtn'] ?></div>
                </div>
                <form method="post" action="logout.php" style="margin:0">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <button type="submit" class="btn btn-no btn-sm"><?= icon('logout', 13) ?> <?= $textbotlang['panel']['settingsSystemInfoTitle'] ?></button>
          </form>
            </div>
            <div class="kv-list">
                <div class="kv">
                    <span class="kv-key"><?= $textbotlang['panel']['settingsThemePreviewLabel'] ?></span>
                    <span class="kv-val"><?= htmlspecialchars($_SESSION['admin_user']) ?></span>
                </div>
                <div class="kv">
                    <span class="kv-key"><?= $textbotlang['panel']['settingsApplyThemeBtn'] ?></span>
                    <span class="kv-val">
                        <?= isset($_SESSION['login_time']) ? date('Y/m/d H:i:s', $_SESSION['login_time']) : '—' ?>
                    </span>
                </div>
                <div class="kv">
                    <span class="kv-key"><?= $textbotlang['panel']['settingsSidebarToggleLabel'] ?></span>
                    <span class="kv-val cm"><?= htmlspecialchars($_SERVER['REMOTE_ADDR'] ?? '—') ?></span>
                </div>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'promotions'): require __DIR__.'/inc/promotions.php'; ?>
<?php elseif ($tab === 'receipts'):
    require __DIR__ . '/inc/card_view.php';
    ?>
<?php elseif ($tab === 'backups'):
    require_once __DIR__ . '/../backup_support.php';
    require __DIR__ . '/inc/backup_view.php';
    ?>

<?php elseif ($tab === 'system'): ?>

    <div class="card fade-up">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['settingsAboutPanelLabel'] ?></div>
            </div>
        </div>
        <div class="kv-list">
            <?php
            $dbVer = '—';
            try {
                $dbVer = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
            } catch (Exception $e) {
            }
            $sysInfo = [
                [$textbotlang['panel']['settingsPanelVersion'], 1.0],
                ['PHP', phpversion()],
                ['MySQL', $dbVer],
                [$textbotlang['panel']['settingsWebServer'], $_SERVER['SERVER_SOFTWARE'] ?? '—'],
                [$textbotlang['panel']['settingsCurrentAdmin'], $_SESSION['admin_user']],
                [$textbotlang['panel']['settingsServerTime'], date('Y/m/d H:i:s')],
                [$textbotlang['panel']['settingsPhpMemory'], ini_get('memory_limit')],
            ];
            foreach ($sysInfo as [$key, $value]):
                ?>
                <div class="kv">
                    <span class="kv-key"><?= $key ?></span>
                    <span class="kv-val cm" style="font-size:.78rem"><?= htmlspecialchars($value) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

<?php endif; ?>

<script src="js/settings.js?v=<?= filemtime(__DIR__ . '/js/settings.js') ?>"></script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
