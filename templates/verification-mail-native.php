<?php

declare(strict_types=1);

return <<<'HTML'
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>确认评论邮箱</title>
</head>
<body style="margin:0;padding:24px;color:#222;font-family:system-ui,sans-serif;font-size:15px;line-height:1.7;">
    <div style="max-width:520px;margin:0 auto;">
        <h1 style="margin:0 0 16px;font-size:22px;">确认评论邮箱</h1>
        <p>请在 <strong>{{hours}} 小时</strong>内打开确认页并点击确认。完成后，请用发起申请的浏览器返回原评论页，重新提交评论。</p>
        <p><a href="{{confirmationUrl}}" style="color:#174ea6;text-decoration:underline;font-weight:700;">打开邮箱确认页</a></p>
        <p><strong>{{warning}}</strong></p>
        <p>若已清除发起申请的浏览器 Cookie，请重新申请验证。</p>
        <p style="margin:24px 0 0;color:#555;font-size:12px;">Powered By <a href="{{projectUrl}}" style="color:inherit;text-decoration:underline;">NekoMailVerify</a></p>
    </div>
</body>
</html>
HTML;
