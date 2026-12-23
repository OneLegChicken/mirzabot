<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
session_start();

if (!empty($_SESSION['admin_user'])) {
  require_auth('self');
  header('Location: ' . panelHome());
  exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
  $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
  $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

  if (!csrf_check_value($_POST['_csrf'] ?? '')) {
    $error = $textbotlang['panel']['loginWrongCredentials'];
  } elseif ($username === '' || $password === '') {
    $error = $textbotlang['panel']['loginEnterCredentials'];
  } elseif (!check_login_rate($ip)) {

    $error = $textbotlang['panel']['loginTooManyAttempts'];
    error_log("Panel login rate limit reached");
  } else {

    $admin = select("admin", "*", "username", $username, "select");

    $dummyHash = '$2y$10$dummy.hash.for.timing.attack.prevention.xxxxxxxxxxxxxxxx';
    $storedHash = $admin ? (string) $admin['password'] : $dummyHash;

    $isCorrect = false;
    $storedIsHash = str_starts_with($storedHash, '$2') || str_starts_with($storedHash, '$argon2');
    if ($storedIsHash) {
      $isCorrect = password_verify($password, $storedHash);
    } elseif ($admin) {
      $isCorrect = hash_equals($storedHash, $password);
    }

    if ($isCorrect && $admin && $admin['rule'] === 'administrator') {

      if (!$storedIsHash) {
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        db_query($pdo, 'UPDATE admin SET password=? WHERE id_admin=?', [$hash, $admin['id_admin']]);
        $admin['password'] = $hash;
      }
      panelSchema($pdo);
      $factor = panelFactor($pdo, (string) $admin['id_admin']);
      $hadFactor = $factor !== null;
      if (!panelVerify($pdo, $factor, panelCode(), true)) {
        $error = $textbotlang['panel']['loginWrongCredentials'] . ' ' . $securityText['failed'];
      } else {
        clear_login_rate($ip);
        panelStart($pdo, $admin, $factor);
        panelAudit('login');
        db_query($pdo, 'DELETE FROM panel_audit WHERE occurred < ?', [time() - 90 * 86400]);
        if ($hadFactor && !$factor) panelAudit('2fa.recovery');
        if ($hadFactor && !$factor) flash('error', $securityText['reset']);
        flash('success', $textbotlang['panel']['loginWelcomeBack'] . $admin['username']);
        header('Location: ' . panelHome());
        exit;
      }
    } else {
      $error = $textbotlang['panel']['loginWrongCredentials'];
      error_log("Panel authentication failed");
    }
    panelAudit('login', 'failed', '', '', (string) ($admin['id_admin'] ?? ''));
  }
}
?>
<!DOCTYPE html>
<html lang="<?= $panelLang ?>" dir="<?= $panelLang === 'fa' ? 'rtl' : 'ltr' ?>">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1">
  <meta name="theme-color" content="#0F172A" id="mtc">
  <title><?= $textbotlang['panel']['loginPanelTitle'] ?></title>
  <link rel="stylesheet" href="css/<?= $panelLang === 'fa' ? 'style' : 'style-ltr' ?>.css?v=<?= filemtime(__DIR__ . '/css/' . ($panelLang === 'fa' ? 'style' : 'style-ltr') . '.css') ?>">
  <script nonce="<?= $panelNonce ?>">(function () { var t = localStorage.getItem('panel-theme') || 'navy'; document.documentElement.setAttribute('data-theme', t); var c = { navy: '#0F172A', purple: '#180D2E', emerald: '#0A1F1C', sunset: '#1A0D0D', slate: '#080808', light: '#F1F5F9', linen: '#FAF7F2', mint: '#F0FDF4', lavender: '#FAF5FF' }; var m = document.getElementById('mtc'); if (m && c[t]) m.content = c[t]; })();</script>
</head>

<body>
  <div class="auth">
    <aside class="auth-aside">
      <div class="auth-mark">
        <div class="dot">M</div>
        <span><?= $textbotlang['panel']['loginHeading'] ?></span>
      </div>
      <div class="auth-quote">
        <cite><?= $textbotlang['panel']['loginPasswordLabel'] ?></cite>
      </div>
      <div class="auth-foot">© <?= date('Y') ?> <?= $textbotlang['panel']['loginPasswordPlaceholder'] ?></div>
    </aside>
    <main class="auth-main">
      <div class="auth-box" style="animation:fadeUp .5s ease-out">
        <h1><?= $textbotlang['panel']['loginButton'] ?></h1>
        <p class="lede"><?= $textbotlang['panel']['loginRememberMe'] ?></p>
        <?php if ($error): ?>
          <div role="alert" class="notice notice-no" style="margin-bottom:20px"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <form class="auth-form" method="POST" autocomplete="on">
          <?php ?>
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
          <div class="field">
            <label for="username"><?= $textbotlang['panel']['loginFooter'] ?></label>
            <input type="text" id="username" name="username" class="input" placeholder="admin"
              value="<?= htmlspecialchars($username ?? '') ?>" autocomplete="username" required autofocus
              maxlength="100">
          </div>
          <div class="field">
            <label for="password"><?= $textbotlang['panel']['loginErrorTitle'] ?></label>
            <input type="password" id="password" name="password" class="input" placeholder="••••••••"
              autocomplete="current-password" required maxlength="200">
          </div>
          <div class="field">
            <label for="code"><?= $securityText['code'] ?></label>
            <input id="code" name="code" class="input" type="password" dir="ltr"
              maxlength="32" autocomplete="one-time-code" spellcheck="false">
          </div>
          <button type="submit" class="btn btn-primary" id="loginBtn">
            <span id="loginText"><?= $textbotlang['panel']['loginShowPassword'] ?></span>
            <span id="loginSpin"
              style="display:none;width:16px;height:16px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:spin .6s linear infinite"></span>
          </button>
        </form>
        <div class="auth-bottom"><?= $textbotlang['panel']['loginHidePassword'] ?></div>
        <div style="margin-top:16px;display:flex;justify-content:center"><?php include __DIR__ . '/inc/lang_menu.php'; ?></div>
      </div>
    <?php require_once dirname(__DIR__) . '/legal.php'; ?>
    <footer dir="ltr" style="margin-top:32px;text-align:center;font-size:.85rem"><?= mirzaLegalNotice() ?></footer>
    </main>
  </div>
  <script src="js/login.js?v=<?= filemtime(__DIR__ . '/js/login.js') ?>"></script>
</body>

</html>
