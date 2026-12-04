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
<body style="margin:0;padding:0;color:#4e342e;font-family:system-ui,'PingFang SC','Microsoft YaHei',sans-serif;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
        <tr>
            <td align="center" style="padding:28px 14px 32px;">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:520px;">
                    <tr aria-hidden="true">
                        <td>
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                                <tr>
                                    <td align="left" width="50%" style="padding-left:37px;font-size:0;line-height:0;">
                                        <span style="display:inline-block;width:0;height:0;line-height:0;vertical-align:bottom;border-left:15px solid transparent;border-right:15px solid transparent;border-bottom:17px solid #ff9dbb;"></span>
                                    </td>
                                    <td align="right" width="50%" style="padding-right:37px;font-size:0;line-height:0;">
                                        <span style="display:inline-block;width:0;height:0;line-height:0;vertical-align:bottom;border-left:15px solid transparent;border-right:15px solid transparent;border-bottom:17px solid #ff9dbb;"></span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td>
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#ffffff" style="background-color:#ffffff;border:2px solid #ff9dbb;border-radius:30px;">
                                <tr>
                                    <td style="padding:25px 24px;font-size:15px;line-height:1.75;color:#4e342e;">
                                        <h1 style="margin:0 0 18px;padding:0 0 12px;border-bottom:1px dashed #ff9dbb;font-size:25px;line-height:1.3;color:#5d4037;">确认评论邮箱</h1>
                                        <p style="margin:0 0 16px;">请在 <strong>{{hours}} 小时</strong>内打开确认页并点击确认。完成后，回到发起申请的浏览器，再次手动发送评论。</p>
                                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                                            <tr>
                                                <td bgcolor="#fff0f5" style="padding:14px 16px;background-color:#fff0f5;border:1px solid #ffd1e0;border-radius:12px;color:#4e342e;">
                                                    <strong>{{warning}}</strong>
                                                </td>
                                            </tr>
                                        </table>
                                        <p style="margin:14px 0 18px;font-size:13px;color:#5d4037;">若已清除发起申请的浏览器 Cookie，请回到评论页重新申请。</p>
                                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                                            <tr>
                                                <td align="right">
                                                    <a href="{{confirmationUrl}}" style="display:inline-block;padding:10px 19px;border:1px solid #5d4037;border-radius:12px;background-color:#5d4037;color:#ffffff;font-weight:700;text-decoration:none;">打开邮箱确认页</a>
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:12px 8px 0;color:#5d4037;font-size:12px;line-height:1.5;">
                            Powered By <a href="{{projectUrl}}" style="color:inherit;text-decoration:underline;">NekoMailVerify</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
HTML;
