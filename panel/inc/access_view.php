<?php
panelRequire('owner');
if ($tab === 'permissions'):
    $admins = db_fetchAll($pdo, "SELECT id_admin, username FROM admin
        WHERE rule='administrator' AND id_admin<>? ORDER BY username", [$owner]);
?>
<section class="card" style="padding:1.2rem">
  <h2 class="card-title"><?= $accessText['permissions'] ?></h2>
  <p><?= $accessText['scope'] ?></p>
  <p><?= $accessText['requires'] ?></p>
  <?php if (!$admins): ?><p><?= $accessText['empty'] ?></p><?php endif; ?>
  <?php foreach ($admins as $account):
      $id = (string) $account['id_admin'];
      $granted = panelGrants($id);
  ?>
    <details style="padding:1rem 0;border-bottom:1px solid var(--bd)">
      <summary style="cursor:pointer"><bdi><?= htmlspecialchars($account['username']) ?> · <?= htmlspecialchars($id) ?></bdi>
        (<?= count($granted) ?>/<?= count(PANEL_GRANTS) ?>)</summary>
      <form method="post" style="display:grid;gap:12px;margin-top:1rem">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="permissions">
        <input type="hidden" name="admin_id" value="<?= htmlspecialchars($id) ?>">
        <?php foreach (PANEL_GRANTS as $key): ?>
          <label><input type="checkbox" name="grants[]" value="<?= $key ?>" <?= in_array($key, $granted, true) ? 'checked' : '' ?>> <?= $accessText[$key] ?></label>
        <?php endforeach; ?>
        <label><?= $textbotlang['panel']['loginErrorTitle'] ?>
          <input class="input" type="password" name="current_password" required autocomplete="current-password">
        </label>
        <?php if ($factor): ?>
          <label><?= $securityText['otp'] ?>
            <input class="input" name="code" dir="ltr" inputmode="numeric" pattern="[0-9]{6}" required autocomplete="one-time-code">
          </label>
        <?php endif; ?>
        <button class="btn btn-primary"><?= $accessText['save'] ?></button>
      </form>
    </details>
  <?php endforeach; ?>
</section>
<?php else:
    $filters = [];
    $clauses = ['occurred >= ?'];
    $params = [time() - 90 * 86400];
    foreach (['actor'=>'actor', 'event'=>'event_name', 'result'=>'outcome', 'subject'=>'subject'] as $name => $column) {
        $value = is_string($_GET[$name] ?? null) ? trim($_GET[$name]) : '';
        if ($value !== '') {
            $filters[$name] = $value;
            $clauses[] = "$column = ?";
            $params[] = $value;
        }
    }
    $page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
    $offset = ($page - 1) * 50;
    $rows = db_fetchAll($pdo, 'SELECT * FROM panel_audit WHERE ' . implode(' AND ', $clauses)
        . " ORDER BY event_id DESC LIMIT 51 OFFSET $offset", $params);
?>
<section class="card" style="padding:1rem">
  <h2 class="card-title"><?= $accessText['audit'] ?></h2>
  <form method="get" style="display:flex;flex-wrap:wrap;gap:10px;align-items:end;margin:1rem 0">
    <input type="hidden" name="tab" value="audit">
    <?php foreach (['actor','subject','event','result'] as $name): ?>
      <label><?= $accessText[$name] ?><input class="input" dir="ltr" name="<?= $name ?>" value="<?= htmlspecialchars($filters[$name] ?? '') ?>"></label>
    <?php endforeach; ?>
    <button class="btn btn-primary"><?= $accessText['filter'] ?></button>
  </form>
  <div style="overflow:auto">
    <table style="width:100%;text-align:start">
      <thead><tr><th>UTC</th><th><?= $accessText['actor'] ?></th><th><?= $accessText['event'] ?></th>
        <th><?= $accessText['subject'] ?></th><th><?= $accessText['result'] ?></th><th>IP</th></tr></thead>
      <tbody>
      <?php foreach (array_slice($rows, 0, 50) as $row): ?>
        <tr dir="ltr">
          <td><?= gmdate('Y-m-d H:i:s', $row['occurred']) ?></td>
          <td><?= htmlspecialchars($row['actor'] ?: '—') ?></td>
          <td><?= htmlspecialchars($row['event_name']) ?><br><small><?= htmlspecialchars($row['detail']) ?></small></td>
          <td><?= htmlspecialchars($row['subject'] ?: '—') ?></td>
          <td><?= htmlspecialchars($row['outcome']) ?></td>
          <td><?= htmlspecialchars($row['address']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if (!$rows): ?><p><?= $accessText['none'] ?></p><?php endif; ?>
  <?php foreach (['newer'=>-1, 'older'=>1] as $name=>$diff):
      if (($diff < 0 && $page === 1) || ($diff > 0 && count($rows) <= 50)) continue; ?>
    <a class="btn btn-ghost" href="?<?= htmlspecialchars(http_build_query(['tab'=>'audit','page'=>$page+$diff] + $filters)) ?>"><?= $accessText[$name] ?></a>
  <?php endforeach; ?>
</section>
<?php endif; ?>
