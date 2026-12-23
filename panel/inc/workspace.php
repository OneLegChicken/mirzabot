<?php
$ui = $textbotlang['panel'];
$viewText = [
    'trends' => ['Activity', 'روند فعالیت', 'Динамика', '业务趋势'],
    'recent' => ['Newest first', 'جدیدترین', 'Сначала новые', '最新注册'],
    'oldest' => ['Oldest first', 'قدیمی‌ترین', 'Сначала старые', '最早注册'],
    'rich' => ['Highest balance', 'بیشترین موجودی', 'Больше средств', '余额最高'],
    'low' => ['Lowest balance', 'کمترین موجودی', 'Меньше средств', '余额最低'],
    'sort' => ['Sort by', 'مرتب‌سازی', 'Сортировка', '排序'],
    'none' => ['No activity yet', 'هنوز فعالیتی ثبت نشده', 'Пока нет операций', '暂无活动'],
    'summary' => ['Recent activity', 'فعالیت‌های اخیر', 'Последняя активность', '最近活动'],
    'unavailable' => ['Some records could not be loaded. Refresh to retry.', 'برخی اطلاعات بارگذاری نشد. صفحه را تازه کنید.', 'Часть данных недоступна. Обновите страницу.', '部分数据加载失败，请刷新。'],
    'all' => ['View all', 'مشاهده همه', 'Показать все', '查看全部'],
    'approve' => ['Confirm', 'تأیید', 'Подтвердить', '确认'],
    'cancel' => ['Cancel', 'انصراف', 'Отмена', '取消'],
];
$viewText = array_map(static fn($v) => $v[$localeIndex], $viewText);

// Only carry known filters between list, profile and moderation forms.
function directoryState(array $input): array
{
    $state = [];
    if (is_string($input['q'] ?? null) && trim($input['q']) !== '') {
        $state['q'] = mb_substr(trim($input['q']), 0, 120);
    }
    foreach (['role'=>['n','n2','f','all'], 'status'=>['active','block'],
              'sort'=>['recent','oldest','rich','low']] as $key=>$allowed) {
        if (in_array($input[$key] ?? null, $allowed, true)) $state[$key] = $input[$key];
    }
    $page = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT);
    if ($page > 1) $state['page'] = min(1000000, $page);
    return $state;
}

function directoryUrl(array $state, ?int $id = null): string
{
    $query = http_build_query(($id === null ? [] : ['id'=>$id]) + $state);
    return ($id === null ? 'users.php' : 'user.php') . ($query === '' ? '' : '?' . $query);
}

function customerControl(int $customer, bool $blocked, array $state, bool $profile = false): void
{
    global $ui, $viewText;
    if (!panelCan('moderate')) return;
    $label = $ui[$blocked ? 'usersUnblockBtn' : 'usersBlockBtn'];
    ?>
    <details class="customer-control">
      <summary class="btn btn-ghost btn-sm"><?= icon($blocked ? 'check' : 'block', 14) ?> <?= $label ?></summary>
      <form method="post" action="user_action.php">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="id" value="<?= $customer ?>">
        <input type="hidden" name="action" value="<?= $blocked ? 'unblock' : 'block' ?>">
        <input type="hidden" name="back" value="<?= $profile ? 'profile' : 'list' ?>">
        <?php foreach ($state as $key=>$value): ?>
          <input type="hidden" name="<?= $key ?>" value="<?= htmlspecialchars((string) $value) ?>">
        <?php endforeach; ?>
        <strong><?= $label ?> <bdi>#<?= $customer ?></bdi>?</strong>
        <button class="btn btn-sm <?= $blocked ? 'btn-primary' : 'btn-no' ?>"><?= $viewText['approve'] ?></button>
        <button class="btn btn-sm btn-ghost" type="button" data-dismiss><?= $viewText['cancel'] ?></button>
      </form>
    </details>
    <?php
}
