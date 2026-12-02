<?php if (!defined('__TYPECHO_ROOT_DIR__')) exit; ?>
<!doctype html>
<html lang="zh-CN">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>确认评论邮箱</title>
<style>
body { margin: 3rem auto; max-width: 38rem; padding: 0 1.25rem; color: #20242a; background: #faf9f7; font: 1rem/1.65 system-ui, sans-serif; }
button { font: inherit; padding: .5rem 1.25rem; }
</style>
<main>
<h1>确认评论邮箱</h1>
<?php if ($mode === 'form'): ?>
<p><strong>仅在您本人刚刚于本站申请验证时确认。确认将授予发起申请的浏览器长期使用此邮箱发表评论的权限；若非本人申请，请勿点击或确认，否则他人可能冒用您的邮箱。</strong></p>
<form method="post">
    <input type="hidden" name="_nmv" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="token">
    <button type="submit" disabled>确认邮箱</button>
</form>
<p id="link-missing" hidden>找不到确认链接中的验证信息，请从邮件重新打开该链接。</p>
<noscript><p>请启用 JavaScript 后重新打开邮件中的确认链接。</p></noscript>
<script nonce="<?= htmlspecialchars($scriptNonce, ENT_QUOTES, 'UTF-8') ?>">
const token = location.hash.slice(1);
if (/^[a-f0-9]{64}$/.test(token)) {
    document.querySelector('input[name=token]').value = token;
    document.querySelector('button').disabled = false;
    history.replaceState(null, '', location.pathname);
} else {
    document.querySelector('#link-missing').hidden = false;
}
</script>
<?php elseif ($mode === 'success'): ?>
<p>邮箱已验证。请回到发起申请的浏览器和原评论页面，再次手动发送评论。</p>
<?php elseif ($mode === 'unavailable'): ?>
<p>暂时无法完成确认，请稍后从邮件重新打开确认链接。</p>
<?php else: ?>
<p>确认链接无效、已使用或已过期。请从发起申请的浏览器重新尝试评论。</p>
<?php endif; ?>
</main>
</html>
