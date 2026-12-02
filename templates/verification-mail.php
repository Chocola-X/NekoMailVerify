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
<body style="margin:0;padding:0;background-color:#fff6f7;color:#402c36;font-family:system-ui,'PingFang SC','Microsoft YaHei',sans-serif;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#fff6f7" style="background-color:#fff6f7;">
        <tr>
            <td align="center" style="padding:28px 14px;">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#ffffff" style="max-width:520px;background-color:#ffffff;border:1px solid #edcdd7;border-radius:14px;">
                    <tr>
                        <td bgcolor="#fbe8ee" style="padding:24px;background-color:#fbe8ee;border-radius:13px 13px 0 0;">
                            <h1 style="margin:0;font-size:24px;line-height:1.35;color:#54283d;">确认评论邮箱</h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:24px;font-size:15px;line-height:1.7;">
                            <p style="margin:0 0 18px;">请在 <strong>{{hours}} 小时</strong>内打开确认页并点击确认。完成后，回到发起申请的浏览器，再次手动发送评论。</p>
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 20px;">
                                <tr>
                                    <td bgcolor="#fff3ed" style="padding:14px 16px;background-color:#fff3ed;border-left:3px solid #cf8164;border-radius:6px;color:#663c2f;">
                                        <strong>{{warning}}</strong>
                                    </td>
                                </tr>
                            </table>
                            <table role="presentation" cellspacing="0" cellpadding="0">
                                <tr>
                                    <td bgcolor="#933c63" style="background-color:#933c63;border-radius:8px;">
                                        <a href="{{confirmationUrl}}" style="display:inline-block;padding:12px 22px;border:1px solid #933c63;border-radius:8px;color:#ffffff;font-weight:700;text-decoration:none;">打开邮箱确认页</a>
                                    </td>
                                </tr>
                            </table>
                            <p style="margin:18px 0 0;font-size:13px;color:#684f5e;">若已清除发起申请的浏览器 Cookie，请回到评论页重新申请。</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
HTML;
