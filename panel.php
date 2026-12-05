<?php

use Typecho\Common;
use Typecho\Date;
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
$requestedPage = (int) $read('page', 20);
$listQuery = ['tab' => $tab, 'q' => $search, 'state' => $filter];
$action = Common::url(Plugin::ADMIN_PATH, Options::alloc()->index);
$csrf = Action::token();
$formStart = static function (?string $operation = null) use ($escape, $action, $csrf): void {
    echo '<form class="nmv-form" method="post" action="', $escape($action), '">';
    echo '<input type="hidden" name="_nmv" value="', $escape($csrf), '">';
    if ($operation !== null) {
        echo '<input type="hidden" name="operation" value="', $escape($operation), '">';
    }
};
$formEnd = static function (string $label) use ($escape): void {
    echo '<div><button type="submit" class="btn">', $escape($label), '</button></div></form>';
};
$date = static fn ($time): string => $time ? (new Date((int) $time))->format('Y-m-d H:i:s') : '—';

try {
    $store = Storage::open();
    $settings = Settings::current();
    if (in_array($tab, ['emails', 'logs', 'grants'], true)) {
        ['rows' => $rows, 'page' => $currentPage, 'pages' => $totalPages, 'total' => $totalRows] =
            $store->listRows($tab, $search, $filter, $requestedPage, $settings->values['pageSize']);
    }
    $numbers = $tab === 'overview' ? $store->overview($settings) : [];
    $list = in_array($tab, ['domains', 'overview'], true) ? EmailPolicy::snapshot() : [];
} catch (Throwable) {
    throw new Exception('暂时无法读取管理数据。', 503);
}

$columns = match ($tab) {
    'logs' => ['时间', '类别', '状态或错误简码', '操作对象', '访客 IP'],
    'grants' => ['邮箱', '授权 ID', '授权时间', '最后续期', '到期', '状态', '操作'],
    default => ['邮箱', '状态', '首次验证', '最近验证', '授权记录', '备注', '操作'],
};
$styleUrl = Common::url(Plugin::NAME . '/assets/admin.css', Options::alloc()->pluginUrl)
    . '?v=' . filemtime(__DIR__ . '/assets/admin.css');
\Typecho\Plugin::factory('admin/header.php')->header = static fn (string $head): string =>
    $head . '<link rel="stylesheet" href="' . $escape($styleUrl) . '">';
include 'header.php';
include 'menu.php';
?>
<main class="main nmv-panel">
<div class="body container">
    <div class="nmv-heading">
        <h2>评论邮箱准入</h2>
        <a href="<?= $escape(Common::url('options-plugin.php?config=' . Plugin::NAME, Options::alloc()->adminUrl)) ?>">插件设置</a>
    </div>
    <nav class="nmv-tabs" aria-label="评论邮箱准入">
        <?php foreach ($links as $key => $label): ?>
        <a<?= $key === $tab ? ' aria-current="page"' : '' ?> href="<?= $escape($url(['tab' => $key])) ?>"><?= $escape($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if ($tab === 'overview'): ?>
    <div class="nmv-grid">
        <?php foreach ($numbers as $label => $value): ?>
        <div class="nmv-stat"><strong><?= $escape($value) ?></strong><span class="nmv-muted"><?= $escape($label) ?></span></div>
        <?php endforeach; ?>
    </div>
    <section class="nmv-card">
        <h3>内置域名名单</h3>
        <p><?= (int) $list['count'] ?> 条，更新于 <?= $escape($date($list['updatedAt'])) ?>。<a href="<?= $escape($url(['tab' => 'domains'])) ?>">查看名单信息</a></p>
        <p class="nmv-muted">SMTP 接受和邮箱确认分别计数。拦截按全站每分钟最多一条采样。</p>
    </section>
    <?php elseif ($tab === 'domains'): ?>
    <div class="nmv-card-layout nmv-domain-layout">
        <section class="nmv-card nmv-policy">
            <h3>域名策略</h3>
            <?php $formStart('domain_policy'); ?>
            <label class="nmv-field">内置临时邮箱黑名单
                <select name="useBuiltInDomains">
                    <option value="1"<?= $settings->values['useBuiltInDomains'] === '1' ? ' selected' : '' ?>>启用</option>
                    <option value="0"<?= $settings->values['useBuiltInDomains'] === '0' ? ' selected' : '' ?>>停用</option>
                </select>
            </label>
            <label class="nmv-field">自定义域名黑名单
                <textarea name="blockedDomains" rows="6" maxlength="65536" spellcheck="false"><?= $escape($settings->values['blockedDomains']) ?></textarea>
                <span class="nmv-muted">每行填写一个域名，包含其子域名。停用内置名单后，自定义黑名单仍然生效。</span>
            </label>
            <label class="nmv-field">自定义域名白名单
                <textarea name="allowedDomains" rows="4" maxlength="65536" spellcheck="false"><?= $escape($settings->values['allowedDomains']) ?></textarea>
                <span class="nmv-muted">仅豁免内置名单中的域名。自定义黑名单优先，邮箱仍需验证。</span>
            </label>
            <?php $formEnd('保存域名策略'); ?>
        </section>
        <section class="nmv-card">
            <h3>查询域名</h3>
            <form class="nmv-form" method="get" action="<?= $escape($panelUrl) ?>">
                <input type="hidden" name="panel" value="<?= $escape(Plugin::PANEL) ?>">
                <input type="hidden" name="tab" value="domains">
                <label class="nmv-field">域名 <input type="text" name="q" required maxlength="150" value="<?= $escape($search) ?>"></label>
                <button type="submit" class="btn primary">查询</button>
            </form>
            <?php if ($search !== ''): try {
                $domain = EmailPolicy::domain(trim($search));
                echo '<p>', $escape($domain), $settings->allows('test@' . $domain) ? ' 允许申请验证。' : ' 禁止申请验证。', '</p>';
            } catch (InvalidArgumentException) { echo '<p class="message error">请输入有效域名。</p>'; } endif; ?>
        </section>
        <section class="nmv-card">
            <h3>内置域名名单</h3>
            <p><?= (int) $list['count'] ?> 条，更新于 <?= $escape($date($list['updatedAt'])) ?>。</p>
            <p>来源 <code><?= $escape($list['source']) ?></code></p>
            <p>SHA-256 <code class="nmv-hash"><?= $escape($list['sha256']) ?></code></p>
            <p class="nmv-muted">当前策略<?= $settings->values['useBuiltInDomains'] === '1' ? '启用' : '停用' ?>内置名单。</p>
            <?php $formStart('domain_update'); $formEnd('从固定上游更新'); ?>
        </section>
    </div>
    <?php elseif ($tab === 'tools'): ?>
    <div class="nmv-card-layout">
        <section class="nmv-card">
            <h3>SMTP 密码</h3>
            <p class="nmv-muted">保存空值可清除本地存储的密码。定义了 NMV_SMTP_PASSWORD 时以配置文件为准。</p>
            <?php $formStart('smtp_password'); ?>
            <label class="nmv-field">密码 <input type="password" name="smtpPassword" maxlength="512" autocomplete="new-password"></label>
            <?php $formEnd('保存密码'); ?>
        </section>
        <section class="nmv-card">
            <h3>测试邮件</h3>
            <p class="nmv-muted">发往当前管理员的账户邮箱。修改 SMTP 设置后可立即重发测试。</p>
            <?php $formStart('smtp_test'); $formEnd('发送 SMTP 测试'); ?>
        </section>
        <section class="nmv-card">
            <h3>数据清理</h3>
            <?php $formStart('cleanup'); $formEnd('执行一批数据清理'); ?>
        </section>
        <section class="nmv-card">
            <h3>网络额度</h3>
            <p class="nmv-muted">解除单项限制保留全站额度记录。</p>
            <?php $formStart('reset_network'); ?>
            <label class="nmv-field">申请 IP <input type="text" name="address" required maxlength="64"></label>
            <?php $formEnd('解除该网络的额度限制'); ?>
        </section>
    </div>
    <?php else: ?>
        <?php if ($tab === 'grants' && $filter !== ''): ?>
        <h3 class="nmv-detail-title"><?= $escape($filter) ?> · <a href="<?= $escape($url(['tab' => 'grants'])) ?>">查看全部授权</a></h3>
        <?php endif; ?>
        <?php if ($tab === 'emails'): ?>
        <div class="nmv-grid nmv-email-tools">
            <section class="nmv-card">
                <h3>预先封禁邮箱</h3>
                <?php $formStart('ban'); ?>
                <label class="nmv-field">邮箱 <input type="email" name="email" required maxlength="150"></label>
                <?php $formEnd('封禁邮箱'); ?>
            </section>
            <section class="nmv-card">
                <h3>登记邮箱或编辑备注</h3>
                <?php $formStart('note'); ?>
                <label class="nmv-field">邮箱 <input type="email" name="email" required maxlength="150"></label>
                <label class="nmv-field">备注 <input type="text" name="note" maxlength="500"></label>
                <?php $formEnd('保存'); ?>
            </section>
        </div>
        <?php endif; ?>
        <form class="nmv-form nmv-filter" method="get" action="<?= $escape($panelUrl) ?>">
            <input type="hidden" name="panel" value="<?= $escape(Plugin::PANEL) ?>">
            <input type="hidden" name="tab" value="<?= $escape($tab) ?>">
            <label class="nmv-field"><?= $tab === 'logs' ? '搜索操作对象或访客 IP' : '搜索邮箱' ?> <input type="text" name="q" maxlength="150" value="<?= $escape($search) ?>"></label>
            <?php if ($tab === 'grants'): ?>
            <?php if ($filter !== ''): ?><input type="hidden" name="state" value="<?= $escape($filter) ?>"><?php endif; ?>
            <?php else: ?>
            <label class="nmv-field">筛选 <select name="state">
                <option value="">全部</option>
                <?php $filters = $tab === 'emails' ? ['banned' => '封禁', 'verified' => '曾验证', 'unknown' => '未验证']
                    : array_map(static fn ($category) => $category[2], Settings::LOGS);
                foreach ($filters as $value => $label): ?>
                <option value="<?= $escape($value) ?>"<?= $value === $filter ? ' selected' : '' ?>><?= $escape($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <?php endif; ?>
            <button type="submit" class="btn primary">筛选</button>
        </form>

        <div class="nmv-table-wrap">
        <table class="typecho-list-table nmv-table" role="table">
          <thead role="rowgroup"><tr role="row"><?php foreach ($columns as $column): ?>
              <th scope="col" role="columnheader"><?= $escape($column) ?></th>
          <?php endforeach; ?></tr></thead>
          <tbody role="rowgroup">
          <?php if ($rows === []): ?><tr role="row"><td role="cell" class="none" colspan="<?= count($columns) ?>">没有符合条件的记录。</td></tr><?php endif; ?>
          <?php foreach ($rows as $row): ?><tr role="row">
            <?php if ($tab === 'logs'): ?>
            <td role="cell" data-label="时间"><span><?= $escape($date($row['created_at'])) ?></span></td>
            <td role="cell" data-label="类别"><span><?= $escape(Settings::LOGS[$row['category']][2] ?? $row['category']) ?></span></td>
            <td role="cell" data-label="状态"><span class="nmv-status<?= in_array($row['event'], ['failed', 'unknown'], true) ? ' nmv-status-danger' : '' ?>"><?= $escape($row['event']) ?></span></td>
            <td role="cell" data-label="操作对象"><span><?= $escape($row['subject'] === '' ? '—' : $row['subject']) ?></span></td>
            <td role="cell" data-label="访客 IP"><span><?= $escape($row['visitor_ip'] ?? '—') ?></span></td>
            <?php elseif ($tab === 'grants'): ?>
            <?php $valid = !$row['revoked_at'] && $row['expires_at'] > time(); ?>
            <td role="cell" data-label="邮箱"><span><?= $escape($row['email']) ?></span></td>
            <td role="cell" data-label="授权 ID"><span><?= (int) $row['id'] ?></span></td>
            <td role="cell" data-label="授权时间"><span><?= $escape($date($row['granted_at'])) ?></span></td>
            <td role="cell" data-label="最后续期"><span><?= $escape($date($row['renewed_at'])) ?></span></td>
            <td role="cell" data-label="到期"><span><?= $escape($date($row['expires_at'])) ?></span></td>
            <td role="cell" data-label="状态"><span class="nmv-status<?= $valid ? ' nmv-status-good' : '' ?>"><?= $row['revoked_at'] ? '已撤销' : ($valid ? '记录有效' : '过期') ?></span></td>
            <td role="cell" data-label="操作">
                <?php if (!$row['revoked_at']): ?><details><summary>撤销授权</summary>
                    <?php $formStart('revoke'); ?>
                    <input type="hidden" name="email" value="<?= $escape($row['email']) ?>">
                    <input type="hidden" name="grant" value="<?= (int) $row['id'] ?>">
                    <?php $formEnd('撤销此授权'); ?>
                </details><?php else: ?><span>—</span><?php endif; ?>
            </td>
            <?php else: ?>
            <td role="cell" data-label="邮箱"><span><?= $escape($row['email']) ?></span></td>
            <td role="cell" data-label="状态"><span class="nmv-status<?= $row['banned'] ? ' nmv-status-danger' : ($row['first_verified_at'] ? ' nmv-status-good' : '') ?>"><?= $row['banned'] ? '封禁' : ($row['first_verified_at'] ? '曾验证' : '未验证') ?></span></td>
            <td role="cell" data-label="首次验证"><span><?= $escape($date($row['first_verified_at'])) ?></span></td>
            <td role="cell" data-label="最近验证"><span><?= $escape($date($row['last_verified_at'])) ?></span></td>
            <td role="cell" data-label="授权记录"><a href="<?= $escape($url(['tab' => 'grants', 'state' => $row['email']])) ?>"><?= (int) $row['grants'] ?> 条</a></td>
            <td role="cell" data-label="备注"><span><?= $escape($row['note'] === '' ? '—' : $row['note']) ?></span></td>
            <td role="cell" data-label="操作"><details><summary>管理邮箱</summary>
                <?php $formStart(); ?>
                <input type="hidden" name="email" value="<?= $escape($row['email']) ?>">
                <select class="nmv-operation" name="operation" aria-label="<?= $escape('管理 ' . $row['email']) ?>" required>
                    <option value="">选择操作</option>
                    <option value="<?= $row['banned'] ? 'unban' : 'ban' ?>"><?= $row['banned'] ? '解封' : '封禁' ?></option>
                    <option value="revoke_all">撤销全部授权</option>
                    <option value="reset_email">解除邮箱额度</option>
                </select>
                <?php $formEnd('执行'); ?>
            </details></td>
            <?php endif; ?>
          </tr><?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <nav class="nmv-pager" aria-label="分页">
            <span>第 <?= $currentPage ?> / <?= $totalPages ?> 页，共 <?= $totalRows ?> 条</span>
            <?php if ($currentPage > 1): ?>
            <a href="<?= $escape($url($listQuery + ['page' => $currentPage - 1])) ?>">上一页</a>
            <?php endif; ?>
            <?php if ($currentPage < $totalPages): ?>
            <a href="<?= $escape($url($listQuery + ['page' => $currentPage + 1])) ?>">下一页</a>
            <?php endif; ?>
            <?php if ($totalPages > 1): ?>
            <form class="nmv-page-jump" method="get" action="<?= $escape($panelUrl) ?>">
                <input type="hidden" name="panel" value="<?= $escape(Plugin::PANEL) ?>">
                <?php foreach ($listQuery as $key => $value): ?>
                <input type="hidden" name="<?= $escape($key) ?>" value="<?= $escape($value) ?>">
                <?php endforeach; ?>
                <label>页码 <input type="number" name="page" min="1" max="<?= $totalPages ?>" value="<?= $currentPage ?>" required></label>
                <button type="submit" class="btn">跳转</button>
            </form>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</div>
</main>
<?php
include 'copyright.php';
include 'common-js.php';
include 'footer.php';
