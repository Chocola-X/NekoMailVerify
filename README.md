# NekoMailVerify

适用于 Typecho 1.3.0 和 NekoEcho 的评论邮箱准入插件，支持 PDO SQLite 和 MariaDB（InnoDB）。首次合法评论触发确认邮件，邮件里的确认只授权原申请浏览器。用户回到原评论页手动再次发送，继续沿用 Typecho 的回复关系、审核和通知。

## 安装与配置

1. 备份 Typecho 数据库及网站配置。保持现有评论、主题 CommentGuard、评论清洗和审核。
2. 同步使用通过门禁复测的 NekoEcho `assets/js/common.js`。它在取 Guard 前锁定同一表单的提交，并给 `NekoEcho:` 返回提示独占 5 秒。期间暂存后续评论结果。插件不会自动覆盖主题，独立补丁和对应基线见 [提示与 SMTP 实测](docs/COMMENT_FEEDBACK.md)。
3. 将 ZIP 解压到 `usr/plugins`，确保路径是 `usr/plugins/NekoMailVerify/Plugin.php`。SQLite 需要 PHP 的 `pdo_sqlite` 扩展。MariaDB 支持 Typecho 的 `Pdo_Mysql` 和 `Mysqli` 适配器，两者均需启用 `pdo_mysql`，并允许插件在当前库创建 InnoDB 表。SMTP TLS 需要 OpenSSL，在线更新需要 curl，Unicode 域名需要 intl。实测版本见 [MariaDB 兼容报告](docs/MARIADB_COMPATIBILITY.md)。
4. 使用固定的 Typecho HTTPS 站点 URL，从该地址访问。启用插件，在插件设置配置 SMTP 主机、账户、发件地址和端口。587 选择 STARTTLS，465 选择隐式 TLS。服务器需使用有效的、主机名匹配的证书。在后台维护页保存密码，或以站点私密配置定义 `NMV_SMTP_PASSWORD`。密码字段不会回显。先向自己的管理员邮箱发测试邮件。
5. 在隔离站确认真实邮件、重试、审核及通知均正常后，由负责人决定是否在正式站启用。现有 EmailVerifyer 若继续运行，其 Hunter 请求可独立发生；其停用或迁移由站点负责人决定。

正式配置只信任 PHP 接收到的 HTTPS 状态、固定站点地址和 `REMOTE_ADDR`。当前版本不解析客户端转发头。反代部署需在可信代理层执行正确的客户端地址恢复，并由 Web 服务器设置受信的 HTTPS 状态。不要将测试用 `NMV_ISOLATED_HTTP` 配入正式站。

## 配额与浏览器行为

默认单邮箱、单公网 IP/IPv6 /64 各一封，单站二十封，均为滚动 24 小时。触发限流时提示命中范围，并按当前额度向上取整到分钟给出可重试时间。SMTP 明确失败或结果不明都占用额度。确认链接默认有效 48 小时，待确认链接仍有效时不会重发。待验证 Cookie 比链接多保留七天，便于确认后返回原浏览器取得长期授权。共享公网 IP 可能导致合格用户碰到限制。用掉全站发送额度不会阻断已有授权及已发行链接。

仅在本人刚在本站申请验证时确认。误确认可能授予他人浏览器用自己的邮箱评论的权利。验证邮件同时包含 NekoEcho 风格的 HTML 卡片和纯文本，均提供确认入口及安全提示。打开邮件链接或扫描 GET 不会认证，必须主动点确认。浏览器需支持确认页的局部脚本，令牌保留在 URL fragment 并从地址栏清除。插件设置中的「邮箱确认页 → 背景图 URL」支持站内图片路径或同源绝对 URL。留空时使用默认渐变，无额外资源请求。清除申请浏览器 Cookie 后需要重新申请。站点基于 Cookie 识别授权，复制 Cookie 等同泄漏凭证。

服务端默认滑动 3650 天，满足条件的 PHP 访问最短每 7 天延长一次。浏览器往往有更短的物理 Cookie 生命周期，缓存或 CDN 未到达 PHP 的访问不会触发续期。同步 SMTP 默认同时处理两次评论验证发信，可在插件设置调整。繁忙时请稍后重试，此次尝试不消耗发送额度。邮件服务器接收后仍可能延迟投递。部署时可在既有 Web 服务器上针对原评论入口配置请求级限流。并发实测见 [提示与 SMTP 实测](docs/COMMENT_FEEDBACK.md)。

## 管理与故障排查

后台可按邮箱封禁、解除封禁、撤销单个或全部授权、搜索以及查看状态、名单、配额和日志。解封后需重新验证。在后台「域名」标签页可以关闭内置临时邮箱黑名单，并维护自定义黑白名单。内置名单默认启用。停用内置名单后，自定义黑名单继续生效。自定义白名单只豁免内置名单，邮箱仍需验证。离线快照可从固定来源人工更新。日志按类别和保留期滚动清理，发送额度独立保留最长窗口。查看 SMTP 错误简码时，同时检查 DNS、端口、TLS 信任路径和服务端账户设置。管理员可在「维护」连续测试 SMTP，邮件发往当前管理员账户的邮箱，与评论验证额度独立。

「浏览器授权」默认从新到旧显示所有已建立的授权，也可以按邮箱搜索。管理员可在「日志」查看和搜索访客完整 IP。发信和 SMTP 错误取申请请求的地址，邮箱确认取确认请求的地址，拦截按全站每分钟最多一条采样。管理员后台操作的访客 IP 列留空。

若普通 AJAX 评论一直无法申请，核对固定 HTTPS URL、NekoEcho CommentGuard、数据库驱动和插件顺序。准入回调必须在实际邮件写入字段的其它评论过滤器之后。仅在修改额外评论 Hook 时重新运行门禁。未知主题需要单独验证。

## 停用和卸载

首次启用直接建立当前数据表。停用会停止准入、续期、确认路由和管理入口。重新启用会恢复原设置和插件数据，仍在有效期内的链接可继续使用。正式安装请使用干净的 NekoMailVerify 表。早期预览版的表结构需要另行处理。

移除 EmailVerifyer 时，先在 Typecho 后台停用，再删除插件目录。旧的 `<表前缀>email_verifyer_cache` 是独立缓存表，可在备份后按需删除。NekoMailVerify 不读取旧 Hunter 缓存，旧评论和新浏览器授权均不依赖它。

明确决定清空插件数据时，先停用并备份，再运行 `php usr/plugins/NekoMailVerify/bin/uninstall.php --confirm=DROP-NEKOMAILVERIFY-DATA`，随后删除插件目录。脚本仅清除当前 Typecho 表前缀下的 NekoMailVerify 表。

PHPMailer 按 LGPL 2.1 提供，原始版本和哈希见 [PHPMailer 来源](vendor/PHPMailer/SOURCE.md)。域名快照按 CC0 1.0 分发，出处见 [域名来源](data/DOMAIN_SOURCE.md)。
