<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth('records');
require_once __DIR__ . '/inc/workspace.php';

$state = directoryState($_GET);
$search = $state['q'] ?? '';
$status = $state['status'] ?? '';
$role = $state['role'] ?? '';
$sort = $state['sort'] ?? 'recent';
$order = [
    'recent'=>'CAST(register AS UNSIGNED) DESC', 'oldest'=>'CAST(register AS UNSIGNED) ASC',
    'rich'=>'CAST(Balance AS SIGNED) DESC', 'low'=>'CAST(Balance AS SIGNED) ASC',
];
$page = $state['page'] ?? 1;
$perPage = 25;
$incomplete = false;

$where = [];
$params = [];

if ($search !== '') {
    $where[] = "(id LIKE ? OR COALESCE(username,'') LIKE ? OR COALESCE(namecustom,'') LIKE ? OR COALESCE(number,'') LIKE ?)";
    $params = ["%$search%", "%$search%", "%$search%", "%$search%"];
}

if ($status !== '') {
    $where[] = "User_Status = ?";
    $params[] = $status;
}

if ($role !== '') {
    $where[] = "agent = ?";
    $params[] = $role;
}

$whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

try {
    $total = db_count($pdo, "SELECT COUNT(*) FROM user $whereSQL", $params);
    $page = min($page, max(1, (int) ceil($total / $perPage)));
    $state['page'] = $page;
    $offset = ($page - 1) * $perPage;
    $users = db_fetchAll($pdo, "SELECT * FROM user $whereSQL ORDER BY {$order[$sort]}, id DESC LIMIT $perPage OFFSET $offset", $params);
} catch (Exception $e) {
    $incomplete = true;
    $total = 0;
    $users = [];
    error_log('users.php: ' . $e->getMessage());
}

$totalPages = max(1, (int) ceil($total / $perPage));

$counts = [];
try {
    $counts = db_fetch($pdo, "SELECT COUNT(*) AS everyone,
        SUM(CASE WHEN User_Status='block' THEN 1 ELSE 0 END) AS blocked,
        SUM(CASE WHEN agent='n' THEN 1 ELSE 0 END) AS agents,
        SUM(CASE WHEN agent='n2' THEN 1 ELSE 0 END) AS advanced FROM user");
} catch (Exception $e) {
    $incomplete = true;
}

$pageTitle = $ui['usersTitle'];
$activeNav = 'users';
$showPageHead = false;
include __DIR__ . '/inc/layout_head.php';
?>
<?php if ($incomplete): ?><p role="alert" class="notice notice-no"><?= $viewText['unavailable'] ?></p><?php endif; ?>
<nav class="overview segments" aria-label="<?= $ui['usersTitle'] ?>">
  <?php foreach ([
    ['everyone','usersHeading','users',[]], ['blocked','usersColId','block',['status'=>'block']],
    ['agents','usersColName','user',['role'=>'n']], ['advanced','usersColUsername','users',['role'=>'n2']]
  ] as [$key,$label,$glyph,$segment]):
    $selected = !$search && $status === ($segment['status'] ?? '') && $role === ($segment['role'] ?? '');
  ?>
    <a class="overview-item" href="<?= htmlspecialchars(directoryUrl($segment + ['sort'=>$sort])) ?>" <?= $selected ? 'aria-current="page"' : '' ?>>
      <span><?= icon($glyph, 17) ?> <?= $ui[$label] ?></span>
      <strong><?= number_format((int) ($counts[$key] ?? 0)) ?></strong>
    </a>
  <?php endforeach; ?>
</nav>
<section class="card directory">
  <form method="get" class="directory-filters">
    <label class="directory-search"><?= $ui['usersAllGroups'] ?>
      <input type="search" class="input" name="q" value="<?= htmlspecialchars($search) ?>" maxlength="120"
        placeholder="<?= htmlspecialchars($ui['usersSearchUserPlaceholder']) ?>" autocomplete="off">
    </label>
    <?php foreach ([
        'status'=>[$ui['dashColStatus'], [''=>$ui['usersColBalance'],'active'=>$ui['usersColGroup'],'block'=>$ui['usersColStatus']]],
        'role'=>[$ui['dashColGroup'], [''=>$ui['usersColActions'],'f'=>$ui['usersColJoinDate'],'n'=>$ui['usersColPhone'],'n2'=>$ui['usersColCustomName'],'all'=>user_role_label('all')]],
        'sort'=>[$viewText['sort'], array_intersect_key($viewText, $order)]
    ] as $key=>[$caption,$options]): ?>
      <label><?= $caption ?>
        <select name="<?= $key ?>" class="select">
          <?php foreach ($options as $value=>$label): ?>
            <option value="<?= $value ?>" <?= ($state[$key] ?? ($key === 'sort' ? 'recent' : '')) === $value ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    <?php endforeach; ?>
    <button class="btn btn-primary"><?= icon('search',16) ?> <?= $ui['usersAllGroups'] ?></button>
  </form>
  <div class="directory-caption">
    <h2><?= $ui['usersHeading'] ?> <span><?= number_format($total) ?></span></h2>
    <?php if ($search !== '' || $role || $status || $sort !== 'recent'): ?>
      <a class="customer-link" href="users.php"><?= $ui['usersAllStatuses'] ?></a>
    <?php endif; ?>
  </div>
  <?php if (!$users): ?>
    <div class="empty"><?= icon('search',28) ?><p><?= $search !== '' || $role || $status ? $ui['usersNoResultFound'] : $ui['usersNoUserYet'] ?></p></div>
  <?php else: ?>
    <table class="customer-table">
      <thead><tr>
        <?php foreach (['dashColUser','usersGroupNormalAgent','dashColBalance','usersStatusActiveFilter','usersStatusBlockedFilter','dashColGroup','dashColStatus'] as $label): ?>
          <th scope="col"><?= $ui[$label] ?></th>
        <?php endforeach; ?>
        <th scope="col"><?= $ui['usersViewBtn'] ?></th>
      </tr></thead>
      <tbody>
      <?php
      $levels=clubLevels(promoRules($pdo));
      $history=$levels ? clubHistoryBatch($pdo,array_column($users,'id'),PHP_INT_MAX) : [];
      foreach ($users as $u):
          $id = (int) $u['id'];
          $url = htmlspecialchars(directoryUrl($state, $id));
          $agent = $u['agent'] ?? 'f';
          $blocked = ($u['User_Status'] ?? '') === 'block';
          $name = ($u['namecustom'] ?? 'none') === 'none' ? '' : trim($u['namecustom']);
          $handle = ($u['username'] ?? 'none') === 'none' ? '' : trim($u['username']);
          $phone = ($u['number'] ?? 'none') === 'none' ? '—' : $u['number'];
      ?>
        <tr>
          <td class="identity">
            <a href="<?= $url ?>">
              <span class="monogram"><?= htmlspecialchars(mb_strtoupper(mb_substr($name ?: $handle ?: '#',0,1))) ?></span>
              <span><bdi><?= htmlspecialchars($name ?: ($handle ? '@'.$handle : '#'.$id)) ?></bdi>
                <?php if ($levels): $badge=clubPosition($levels,$history[$id]['count']??0)['tier']; ?>
                <small>🏆 <?= htmlspecialchars($badge['title']) ?> · <?= $badge['percent'] ?>%</small>
                <?php endif ?>
                <small dir="ltr"><?= $id ?> <?= $name && $handle ? ' · @'.htmlspecialchars($handle) : '' ?></small>
              </span>
            </a>
          </td>
          <td data-field="<?= $ui['usersGroupNormalAgent'] ?>"><bdi><?= htmlspecialchars($phone) ?></bdi></td>
          <td data-field="<?= $ui['dashColBalance'] ?>"><strong><?= number_format((int) ($u['Balance'] ?? 0)) ?></strong> <?= $ui['usersPaginationNext'] ?></td>
          <td data-field="<?= $ui['usersStatusActiveFilter'] ?>"><?= number_format((int) ($u['score'] ?? 0)) ?></td>
          <td data-field="<?= $ui['usersStatusBlockedFilter'] ?>"><?= safe_date($u['register'] ?? null) ?></td>
          <td data-field="<?= $ui['dashColGroup'] ?>"><?= user_role_label($agent) ?></td>
          <td data-field="<?= $ui['dashColStatus'] ?>"><span class="tag <?= $blocked ? 'tag-no' : 'tag-ok' ?>"><?= $ui[$blocked ? 'userStatusBlocked' : 'userStatusActive'] ?></span></td>
          <td><div class="customer-tools">
            <a href="<?= $url ?>" class="btn btn-ghost btn-sm"><?= icon('eye',15) ?> <?= $ui['usersViewBtn'] ?></a>
            <?php customerControl($id, $blocked, $state); ?>
          </div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  <?php $pagerQuery = $state; unset($pagerQuery['page']); $pagerLabel = $ui['pagerUsers']; include __DIR__ . '/inc/pager.php'; ?>
</section>
<script src="js/users.js?v=<?= filemtime(__DIR__ . '/js/users.js') ?>"></script>
<?php include __DIR__ . '/inc/layout_foot.php'; ?>
