<?php

use Typecho\Common;
use Typecho\Widget\Exception;
use TypechoPlugin\NekoMailVerify\Action;
use TypechoPlugin\NekoMailVerify\Plugin;
use Widget\Options;
use Widget\User;

if (!defined('__TYPECHO_ADMIN__')) {
    exit;
}
if (!User::alloc()->pass('administrator', true)) {
    throw new Exception('没有管理权限。', 403);
}

include 'header.php';
include 'menu.php';

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$action = Common::url(Plugin::ADMIN_PATH, Options::alloc()->index);
?>
<main class="main">
<div class="body container">
    <div class="typecho-page-title"><h2>评论邮箱准入</h2></div>
    <form method="post" action="<?= $escape($action) ?>">
        <input type="hidden" name="_nmv" value="<?= $escape(Action::token()) ?>">
        <p><label>邮箱 <input name="email" type="email" required maxlength="150"></label></p>
        <p><label>授权 ID（仅撤销单项时填写） <input name="grant" type="number" min="1"></label></p>
        <p><label>操作
            <select name="operation" required>
                <option value="">选择操作</option>
                <option value="ban">封禁邮箱并撤销授权</option>
                <option value="unban">解封邮箱</option>
                <option value="revoke_all">撤销邮箱的全部授权</option>
                <option value="revoke">撤销指定授权</option>
            </select>
        </label></p>
        <p><label><input type="checkbox" required> 确认执行所选操作</label></p>
        <p><button type="submit" class="btn primary">执行</button></p>
    </form>
</div>
</main>
<?php include 'footer.php'; ?>
