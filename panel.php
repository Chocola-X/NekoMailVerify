<?php

use Typecho\Common;
use Typecho\Widget\Exception;
use TypechoPlugin\NekoMailVerify\Action;
use TypechoPlugin\NekoMailVerify\EmailPolicy;
use TypechoPlugin\NekoMailVerify\Plugin;
use TypechoPlugin\NekoMailVerify\Settings;
use TypechoPlugin\NekoMailVerify\Storage;
use Widget\Options;
use Widget\User;

if (!defined('__TYPECHO_ADMIN__')) {
    exit;
}
if (!User::alloc()->pass('administrator', true)) {
    throw new Exception('没有管理权限。', 403);
}
header('Cache-Control: private, no-store');
require_once __DIR__ . '/src/EmailPolicy.php';
require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/Storage.php';

$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$read = static fn (string $key, int $max): string => isset($_GET[$key]) && is_string($_GET[$key])
    && strlen($_GET[$key]) <= $max ? $_GET[$key] : '';
$links = ['overview' => '总览', 'emails' => '邮箱管理', 'grants' => '浏览器授权', 'domains' => '域名', 'logs' => '日志', 'tools' => '维护'];
$panelUrl = Common::url('extending.php', Options::alloc()->adminUrl);
$url = static fn (array $params): string => $panelUrl . '?' . http_build_query(['panel' => Plugin::PANEL] + $params);
$tab = $read('tab', 20);
$tab = isset($links[$tab]) ? $tab : 'overview';
$search = $read('q', 150);
$filter = $read('state', 150);
$currentPage = max(1, min(1001, (int) $read('page', 4)));
$action = Common::url(Plugin::ADMIN_PATH, Options::alloc()->index);
$csrf = Action::token();
$formStart = static function (string $operation) use ($escape, $action, $csrf): void {
    echo '<form method="post" action="', $escape($action), '"><input type="hidden" name="_nmv" value="',
        $escape($csrf), '"><input type="hidden" name="operation" value="', $escape($operation), '">';
};
$formEnd = static function (string $label) use ($escape): void {
    echo '<label><input type="checkbox" name="confirm" value="yes" required> 确认</label> ',
        '<button type="submit" class="btn">', $escape($label), '</button></form>';
};
$date = static fn ($time): string => $time ? gmdate('Y-m-d H:i:s', (int) $time) . ' UTC' : '—';

try {
    $store = Storage::open();
    $settings = Settings::current();
    $rows = in_array($tab, ['emails', 'logs', 'grants'], true)
        ? $store->listRows($tab, $search, $filter, $currentPage) : [];
    $numbers = $tab === 'overview' ? $store->overview($settings) : [];
    $list = in_array($tab, ['domains', 'overview'], true) ? EmailPolicy::snapshot() : [];
} catch (Throwable) {
    throw new Exception('暂时无法读取管理数据。', 503);
}

include 'header.php';
include 'menu.php';
?>
<div class="main"><div class="body container">
    <div class="typecho-page-title"><h2>评论邮箱准入</h2></div>
    <p><?php foreach ($links as $key => $label): ?>
        <a<?= $key === $tab ? ' aria-current="page"' : '' ?> href="<?= $escape($url(['tab' => $key])) ?>"><?= $escape($label) ?></a>　<?php endforeach; ?>
    </p>

    <?php if ($tab === 'overview'): ?>
    <div class="row">
        <?php foreach ($numbers as $label => $value): ?>
        <div class="col-mb-12 col-tb-4"><p><strong><?= $escape($value) ?></strong><br><?= $escape($label) ?></p></div>
        <?php endforeach; ?>
    </div>
    <p>内置名单 <?= (int) $list['count'] ?> 条，<?= $escape($date($list['updatedAt'])) ?>。SMTP 接受和邮箱确认分别计数。拦截按全站每分钟最多一条采样。</p>
    <?php elseif ($tab === 'domains'): ?>
    <p>离线名单 <?= (int) $list['count'] ?> 条。来源 <?= $escape($list['source']) ?>，时间 <?= $escape($date($list['updatedAt'])) ?>。</p>
    <p>SHA-256 <code><?= $escape($list['sha256']) ?></code>。自定义黑白名单在插件设置中维护。</p>
    <form method="get" action="<?= $escape($panelUrl) ?>">
        <input type="hidden" name="panel" value="<?= $escape(Plugin::PANEL) ?>">
        <input type="hidden" name="tab" value="domains">
        <label>查询域名 <input name="q" maxlength="150" value="<?= $escape($search) ?>"></label>
        <button type="submit" class="btn">查询</button>
    </form>
    <?php if ($search !== ''): try {
        $domain = EmailPolicy::domain(trim($search));
        echo '<p>', $escape($domain), $settings->allows('test@' . $domain) ? ' 允许申请验证。' : ' 禁止申请验证。', '</p>';
    } catch (InvalidArgumentException) { echo '<p>请输入有效域名。</p>'; } endif; ?>
    <?php $formStart('domain_update'); $formEnd('从固定上游更新'); ?>
    <?php elseif ($tab === 'tools'): ?>
    <?php $formStart('smtp_password'); ?>
      <label>SMTP 密码 <input type="password" name="smtpPassword" maxlength="512" autocomplete="new-password"></label>
      <p>保存空值可清除本地存储的密码。配置文件若定义了 NMV_SMTP_PASSWORD，以其为准。</p>
    <?php $formEnd('保存密码'); ?>
    <?php $formStart('smtp_test'); $formEnd('向当前管理员邮箱发送 SMTP 测试'); ?>
    <?php $formStart('cleanup'); $formEnd('执行一批数据清理'); ?>
    <?php $formStart('reset_network'); ?>
      <label>申请 IP <input name="address" required maxlength="64"></label>
    <?php $formEnd('解除该网络的额度限制'); ?>
    <p>解除单项限制保留全站额度记录。SMTP 测试每小时一封。</p>
    <?php else: ?>
    <?php if ($tab !== 'grants'): ?>
    <form method="get" action="<?= $escape($panelUrl) ?>">
        <input type="hidden" name="panel" value="<?= $escape(Plugin::PANEL) ?>">
        <input type="hidden" name="tab" value="<?= $escape($tab) ?>">
        <label>搜索 <input name="q" maxlength="150" value="<?= $escape($search) ?>"></label>
        <label>筛选 <select name="state">
            <option value="">全部</option>
            <?php $optionsForFilter = $tab === 'emails' ? ['banned' => '封禁', 'verified' => '曾验证', 'unknown' => '未验证']
                : array_map(static fn ($category) => $category[2], Settings::LOGS);
            foreach ($optionsForFilter as $value => $label): ?>
            <option value="<?= $escape($value) ?>"<?= $value === $filter ? ' selected' : '' ?>><?= $escape($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <button type="submit" class="btn">筛选</button>
    </form>
    <?php else: ?><h3><?= $escape($filter) ?></h3><?php endif; ?>
    <div class="typecho-table-wrap">
    <table class="typecho-list-table">
      <thead><tr><?php foreach (match ($tab) {
          'logs' => ['时间', '类别', '状态或错误简码', '邮箱及脱敏网段'],
          'grants' => ['授权 ID', '授权时间', '最后续期', '到期', '状态', '操作'],
          default => ['邮箱', '状态', '首次验证', '最近验证', '授权记录', '备注', '操作'],
      } as $col): ?><th><?= $escape($col) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php if ($rows === []): ?><tr><td colspan="7">没有符合条件的记录。</td></tr><?php endif; ?>
      <?php foreach (array_slice($rows, 0, 30) as $row): ?><tr>
        <?php if ($tab === 'logs'): ?>
        <td><?= $escape($date($row['created_at'])) ?></td><td><?= $escape(Settings::LOGS[$row['category']][2] ?? $row['category']) ?></td>
        <td><?= $escape($row['event']) ?></td><td><?= $escape($row['subject']) ?></td>
        <?php elseif ($tab === 'grants'): ?>
        <td><?= (int) $row['id'] ?></td><td><?= $escape($date($row['granted_at'])) ?></td>
        <td><?= $escape($date($row['renewed_at'])) ?></td><td><?= $escape($date($row['expires_at'])) ?></td>
        <td><?= $row['revoked_at'] ? '已撤销' : ($row['expires_at'] <= time() ? '过期' : '记录有效') ?></td>
        <td><?php if (!$row['revoked_at']): $formStart('revoke'); ?>
        <input type="hidden" name="email" value="<?= $escape($filter) ?>"><input type="hidden" name="grant" value="<?= (int) $row['id'] ?>">
        <?php $formEnd('撤销此授权'); endif; ?></td>
        <?php else: ?>
        <td><?= $escape($row['email']) ?></td>
        <td><?= $row['banned'] ? '封禁' : ($row['first_verified_at'] ? '曾验证' : '未验证') ?></td>
        <td><?= $escape($date($row['first_verified_at'])) ?></td><td><?= $escape($date($row['last_verified_at'])) ?></td>
        <td><a href="<?= $escape($url(['tab' => 'grants', 'state' => $row['email']])) ?>"><?= (int) $row['grants'] ?> 条</a></td>
        <td><?= $escape($row['note']) ?></td><td>
        <?php foreach ([$row['banned'] ? 'unban' : 'ban' => $row['banned'] ? '解封' : '封禁',
            'revoke_all' => '撤销全部授权', 'reset_email' => '解除邮箱额度'] as $op => $label):
            $formStart($op); ?><input type="hidden" name="email" value="<?= $escape($row['email']) ?>"><?php $formEnd($label); endforeach; ?>
        </td>
        <?php endif; ?>
      </tr><?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <p>
    <?php if ($currentPage > 1): ?><a href="<?= $escape($url(['tab' => $tab, 'q' => $search, 'state' => $filter, 'page' => $currentPage - 1])) ?>">上一页</a>　<?php endif; ?>
      第 <?= $currentPage ?> 页
    <?php if (count($rows) > 30 && $currentPage < 1001): ?>　<a href="<?= $escape($url(['tab' => $tab, 'q' => $search, 'state' => $filter, 'page' => $currentPage + 1])) ?>">下一页</a><?php endif; ?>
    </p>
    <?php if ($tab === 'emails'): ?>
    <?php $formStart('ban'); ?><label>邮箱 <input type="email" name="email" required maxlength="150"></label><?php $formEnd('预先封禁该邮箱'); ?>
    <?php $formStart('note'); ?><label>邮箱 <input type="email" name="email" required maxlength="150"></label>
    <label>备注 <input name="note" maxlength="500"></label><?php $formEnd('登记邮箱或保存备注'); ?>
    <?php endif; endif; ?>
</div></div>
<?php include 'footer.php'; ?>
