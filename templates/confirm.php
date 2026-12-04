<?php
use TypechoPlugin\NekoMailVerify\Plugin;

if (!defined('__TYPECHO_ROOT_DIR__')) exit;
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $mode === 'success' ? '邮箱已验证' : '确认评论邮箱' ?></title>
<?php if ($background !== ''): ?><link rel="icon" href="data:,"><?php endif; ?>
<style>
:root {
    color-scheme: light;
    --cream: #fff8e1;
    --pink: #ff9dbb;
    --pink-light: #ffd1e0;
    --blush: #fff0f5;
    --choco: #5d4037;
    --text: #4e342e;
}
* { box-sizing: border-box; }
body {
    display: grid;
    place-items: center;
    min-height: 100vh;
    min-height: 100svh;
    margin: 0;
    padding: clamp(2rem, 5vw, 3rem) clamp(1rem, 5vw, 3rem);
    background: linear-gradient(145deg, var(--cream), var(--blush));
    color: var(--text);
    font: 1rem/1.75 system-ui, -apple-system, "PingFang SC", "Microsoft YaHei", sans-serif;
}
.page-background {
    position: fixed;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
    opacity: .72;
    pointer-events: none;
}
.card-shell {
    position: relative;
    z-index: 1;
    width: min(100%, 35rem);
}
.card-shell::before,
.card-shell::after {
    content: '';
    position: absolute;
    z-index: 2;
    top: -1.05rem;
    width: 2.5rem;
    height: 2.5rem;
    border: solid var(--pink);
    border-width: 2px 0 0 2px;
    border-radius: 5px 0 0;
    background: #fff;
    transform: rotate(45deg);
    clip-path: polygon(0 0, 100% 0, 0 100%);
    pointer-events: none;
}
.card-shell::before { left: 2.5rem; }
.card-shell::after { right: 2.5rem; }
.card {
    position: relative;
    padding: clamp(1.25rem, 5vw, 2.5rem);
    border: 2px solid var(--pink);
    border-radius: 1.875rem;
    background: #fff;
    box-shadow: 0 .75rem 2rem rgba(93, 64, 55, .09);
}
h1 {
    margin: 0 0 1.25rem;
    padding-bottom: .75rem;
    border-bottom: 1px dashed var(--pink);
    color: var(--choco);
    font-size: clamp(1.5rem, 4.5vw, 2rem);
    line-height: 1.3;
}
p { margin: 0; }
.notice {
    display: grid;
    gap: .5rem;
    padding: .875rem 1rem;
    border: 1px solid var(--pink-light);
    border-radius: .75rem;
    background: var(--blush);
}
.notice p:first-child { text-wrap: balance; }
form { display: flex; justify-content: flex-end; margin-top: 1.25rem; }
button {
    min-height: 2.75rem;
    padding: .5rem 1.4rem;
    border: 1px solid transparent;
    border-radius: .75rem;
    background: var(--choco);
    color: #fff;
    font: inherit;
    font-weight: 700;
    cursor: pointer;
}
button:hover:not(:disabled) { background: var(--pink); color: var(--text); }
button:focus-visible { outline: 2px solid var(--choco); outline-offset: 3px; }
button:disabled {
    border-color: #eddbd7;
    background: #f5ebe8;
    color: #76594f;
    cursor: not-allowed;
}
.hint { margin-top: .75rem; color: var(--choco); }
.hint[hidden] { display: none; }
.attribution {
    margin-top: 1.25rem;
    border-top: 1px solid var(--pink-light);
    padding-top: .75rem;
    color: var(--choco);
    font-size: .8125rem;
    text-align: center;
}
.attribution a { color: inherit; }
</style>
</head>
<body>
<?php if ($background !== ''): ?>
<img class="page-background" src="<?= htmlspecialchars($background, ENT_QUOTES, 'UTF-8') ?>" alt="" referrerpolicy="no-referrer">
<?php endif; ?>
<div class="card-shell">
<main class="card">
<?php if ($mode === 'form'): ?>
<h1>确认评论邮箱</h1>
<div class="notice">
    <p><strong>仅在您本人刚刚于本站申请验证时确认。</strong></p>
    <p>确认将授予发起申请的浏览器长期使用此邮箱发表评论的权限；若非本人申请，请勿点击或确认，否则他人可能冒用您的邮箱。</p>
</div>
<form method="post">
    <input type="hidden" name="_nmv" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="token">
    <button type="submit" disabled>确认邮箱</button>
</form>
<p class="hint" id="link-missing" hidden>找不到确认链接中的验证信息，请从邮件重新打开该链接。</p>
<noscript><p class="hint">请启用 JavaScript 后重新打开邮件中的确认链接。</p></noscript>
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
<h1>邮箱已验证</h1>
<p>请回到发起申请的浏览器和原评论页面，再次手动发送评论。</p>
<?php elseif ($mode === 'unavailable'): ?>
<h1>暂时无法完成确认</h1>
<p>请稍后从邮件重新打开确认链接。</p>
<?php else: ?>
<h1>无法确认邮箱</h1>
<p>确认链接无效、已使用或已过期。请从发起申请的浏览器重新尝试评论。</p>
<?php endif; ?>
<footer class="attribution">Powered By <a href="<?= htmlspecialchars(Plugin::PROJECT_URL, ENT_QUOTES, 'UTF-8') ?>" rel="noreferrer">NekoMailVerify</a></footer>
</main>
</div>
</body>
</html>
