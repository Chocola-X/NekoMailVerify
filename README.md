# NekoMailVerify

NekoMailVerify 是一个 Typecho 评论邮箱验证插件。访客首次用某个邮箱在当前浏览器提交评论时，会收到一封验证邮件。完成确认后，回到原浏览器重新提交，评论进入 Typecho 原有的审核和通知流程。

## 功能

- 按邮箱和浏览器授予评论权限，支持在另一台设备打开邮件确认。
- 管理员可查看日志、封禁邮箱、撤销单个浏览器的授权，并维护域名黑白名单。
- 邮箱、IP 和全站分别限制验证邮件发送。成功确认后释放本次申请占用的邮箱和 IP 额度，全站额度继续计数。
- NekoEcho 使用主题对白及猫耳邮件卡片。Typecho 原生评论表单使用中性错误提示和简约邮件。

## 运行环境

| 项目 | 要求 |
| --- | --- |
| Typecho | 已在 Typecho 1.3.0 实测 |
| PHP | 已在 PHP 8.5 实测。SMTP TLS 需要 OpenSSL，在线更新域名名单需要 curl，国际化域名需要 intl |
| 数据库 | SQLite 需启用 `pdo_sqlite`。MariaDB 需支持 InnoDB，并启用 `pdo_mysql`。Typecho 的 `Pdo_Mysql` 和 `Mysqli` 适配器均已实测 |
| 站点 | 固定 HTTPS URL，数据库账户可创建插件表 |
| 主题 | NekoEcho 需使用配套主题补丁。Typecho 默认主题需启用原生反垃圾保护 |

其他主题若沿用 Typecho 原生表单，可以使用原生错误响应。自行接管 AJAX 评论的主题需单独验证是否能显示提示。原生错误页会离开文章，草稿恢复取决于主题和浏览器。

[主题补丁与适配说明](docs/COMMENT_FEEDBACK.md) · [MariaDB 兼容报告](docs/MARIADB_COMPATIBILITY.md)

## 安装

1. 备份站点配置和数据库。若 [GitHub Releases](https://github.com/Chocola-X/NekoMailVerify/releases) 提供了插件包，将其解压到 Typecho 的 `usr/plugins` 目录。也可下载仓库源码，将解压后的文件夹命名为 `NekoMailVerify` 后放入同一目录。仓库已包含邮件依赖和初始域名名单。
2. 确认入口位于 `usr/plugins/NekoMailVerify/Plugin.php`，并确保 PHP-FPM 用户可以进入各级目录并读取插件文件。
3. 在「控制台 → 插件」启用 NekoMailVerify。首次启用会创建插件表。
4. 使用 NekoEcho 时，按[主题补丁说明](docs/COMMENT_FEEDBACK.md)更新主题文件。使用 Typecho 默认主题时，在「设置 → 评论」启用「开启反垃圾保护」。

早期预览版的数据库表结构需要单独迁移。若准备替换旧插件，请先核对[发布清单](docs/RELEASE_CHECKLIST.md)。

## 配置 SMTP

在插件设置填写服务器、端口、账号和发件地址。587 通常使用 STARTTLS，465 通常使用隐式 TLS，以邮件服务商提供的配置为准。

在「控制台 → 评论邮箱准入 → 维护」保存 SMTP 密码或授权码，然后发送一封测试邮件。测试邮件发往当前管理员的账户邮箱。密码保存后不会回显。站点私密配置中的 `NMV_SMTP_PASSWORD` 优先于后台存储的密码。

正式站需通过配置的 HTTPS 地址访问。经过反向代理时，PHP 使用 Web 服务器提供的 HTTPS 状态和 `REMOTE_ADDR`。由可信代理配置实际访客地址恢复。

## 验证与额度

1. 访客提交评论，插件发送验证邮件并提示确认。
2. 访客打开邮件并主动点击确认。确认只授权发起申请的浏览器。
3. 访客回到原浏览器和评论页，再次手动提交评论。

默认确认链接有效 48 小时。同一浏览器已有有效的待确认链接时，重复提交会复用该申请。邮箱和 IP 默认各允许一次尚未确认的申请，全站默认允许 20 次发信预留，均按滚动 24 小时计算。发信失败或超时仍占用额度。清除浏览器 Cookie 后需重新验证。

## 后台管理

- **邮箱管理、浏览器授权**可搜索邮箱、封禁或撤销已建立的授权。
- **域名**可启停内置临时邮箱名单，并维护自定义黑白名单。自定义白名单只豁免内置名单，邮箱仍需验证。
- **日志**可查看发信、确认、SMTP 错误和拦截样本。访客 IP 仅在管理员后台显示。
- **维护**提供 SMTP 测试、清理和解除网络额度限制。

停用会保留插件配置和数据。需要永久清空数据时，先停用并备份，再从站点根目录执行以下命令，最后删除插件目录。

```bash
php usr/plugins/NekoMailVerify/bin/uninstall.php --confirm=DROP-NEKOMAILVERIFY-DATA
```

## 问题反馈与贡献

欢迎提交 [Issue](https://github.com/Chocola-X/NekoMailVerify/issues) 或 [Pull Request](https://github.com/Chocola-X/NekoMailVerify/pulls)。反馈问题时请附上插件、Typecho、PHP 和数据库版本、使用的主题、复现步骤及后台错误简码。分享日志前请移除密码、验证链接和访客个人信息。

[变更记录](CHANGELOG.md) · [发布清单与测试证据](docs/RELEASE_CHECKLIST.md) · [安全模型](docs/SECURITY_MODEL.md)

## 许可证

项目采用 [AGPL 3.0](LICENSE)。邮件组件 [PHPMailer](vendor/PHPMailer/SOURCE.md) 采用 LGPL 2.1，[内置域名快照](data/DOMAIN_SOURCE.md) 采用 CC0 1.0。
