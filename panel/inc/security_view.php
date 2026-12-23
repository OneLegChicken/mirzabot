<?php
$now = time();
$devices = db_fetchAll($pdo, 'SELECT sid,address,seen FROM panel_sessions
    WHERE owner_id=? AND seen>? AND issued>? ORDER BY seen DESC',
    [$owner, $now - PANEL_IDLE, $now - PANEL_LIFETIME]);
$setup = $_SESSION['setup'] ?? null;
$mode = $factor ? 'disable' : ($setup ? 'enable' : 'start');
?>
<p style="margin-bottom:1rem"><?= $securityText['limits'] ?></p>
<div class="two-col" style="margin-bottom:1rem">
  <section class="card" style="padding:1.2rem">
    <h2 class="card-title"><?= $securityText['title'] ?></h2>
    <form method="post" style="display:grid;gap:12px;margin-top:1rem">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <?php if ($mode === 'enable'): ?>
        <p><?= $securityText['setup'] ?></p>
        <code dir="ltr" id="setup-key" style="overflow-wrap:anywhere"><?= panelBase32($setup['raw']) ?></code>
        <p><?= $securityText['save'] ?></p>
        <code dir="ltr" id="recovery-key" style="overflow-wrap:anywhere"><?= $setup['recovery'] ?></code>
        <label><input type="checkbox" name="saved" value="1" required> <?= $securityText['saved'] ?></label>
      <?php endif; ?>
      <label><?= $textbotlang['panel']['loginErrorTitle'] ?>
        <input class="input" type="password" name="current_password" required autocomplete="current-password">
      </label>
      <?php if ($mode !== 'start'): ?>
        <label><?= $securityText['otp'] ?>
          <input class="input" name="code" dir="ltr" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" required>
        </label>
      <?php endif; ?>
      <button class="btn <?= $factor ? 'btn-no' : 'btn-primary' ?>" name="action" value="<?= $mode ?>"><?= $securityText[$mode] ?></button>
      <?php if ($mode === 'enable'): ?>
        <button class="btn btn-ghost" name="action" value="cancel" formnovalidate><?= $securityText['cancel'] ?></button>
      <?php endif; ?>
    </form>
  </section>
  <section class="card" style="padding:1.2rem">
    <h2 class="card-title"><?= $securityText['sessions'] ?></h2>
    <?php foreach ($devices as $device): ?>
      <form method="post" style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin:1rem 0">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <div style="overflow-wrap:anywhere"><bdi><?= htmlspecialchars($device['address']) ?></bdi><br>
          <small><?= $securityText['seen'] ?> · <?= date('Y-m-d H:i', $device['seen']) ?></small>
        </div>
        <?php if ($device['sid'] === panelSid()): ?>
          <strong><?= $securityText['current'] ?></strong>
        <?php else: ?>
          <input type="hidden" name="sid" value="<?= htmlspecialchars($device['sid']) ?>">
          <button class="btn btn-ghost" name="action" value="revoke"><?= $securityText['revoke'] ?></button>
        <?php endif; ?>
      </form>
    <?php endforeach; ?>
    <?php if (count($devices) > 1): ?>
      <form method="post">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <button class="btn btn-no" name="action" value="others"><?= $securityText['others'] ?></button>
      </form>
    <?php endif; ?>
  </section>
</div>
