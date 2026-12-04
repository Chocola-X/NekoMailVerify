# 0.9.15-preview 交付清单

- [x] 插件独立目录、Typecho 生命周期、源码、README 和 CHANGELOG。
- [x] PHPMailer v7.3.0 源码及 LGPL 2.1 许可证，隔离命名空间。
- [x] 固定临时域名快照及 CC0 许可证，离线查询。
- [x] 已批准的 NekoEcho 门禁修复，隔离 Chromium、SMTP、HTTPS 和多 worker 实测。
- [x] 隔离试装 ZIP，见 [安装验收](evidence/release-smoke.txt)、[ZIP HTTP 复测](evidence/release-http.txt) 与 [ZIP 浏览器复测](evidence/release-browser.json)。
- [x] 隔离目标环境 P0 实测覆盖，见 [验收矩阵](TEST_REPORT.md)。
- [x] MariaDB PDO 与 Mysqli 的隔离 HTTP 流程及备份恢复副本启停，见 [MariaDB 兼容报告](MARIADB_COMPATIBILITY.md)。
- [x] 五秒独占与结果队列、全部插件状态提示、临到期确认、SMTP 并发保护复测，见 [提示与 SMTP 实测](COMMENT_FEEDBACK.md)。
- [x] 首次安装直接创建当前表。全新 SQLite 与 MariaDB 站点完成真实发信、跨设备确认和评论。停用后重新启用恢复原有设置与授权。[SQLite](evidence/first-install/sqlite-http.txt) · [MariaDB PDO](evidence/first-install/mariadb-http.txt) · [MariaDB Mysqli](evidence/first-install/mysqli-http.txt) · [离线试装](evidence/first-install/release-smoke.txt)
- [x] 干净安装后的全状态对白与独占顺序复测。[对白](evidence/first-install/messages.json) · [浏览器流程](evidence/first-install/dialogue.txt)
- [x] 0.9.9-preview 已实测连续两次管理员 SMTP 测试，评论额度独立计数。[后台 SMTP 记录](evidence/email-template/http-smtp.txt)
- [x] 验证邮件仅保留 NekoEcho 信息卡片。实发邮件的 HTML 与纯文本确认链接一致。[邮件预览](evidence/visitor-audit/email.png)
- [x] 浏览器授权默认显示全部，验证了邮箱筛选、单项撤销及访客 IP 的显示和搜索。管理员审计的访客 IP 留空。[SQLite HTTP](evidence/visitor-audit/sqlite-http.txt) · [MariaDB HTTP](evidence/visitor-audit/mariadb-http.txt) · [授权截图](evidence/visitor-audit/grants.png) · [日志截图](evidence/visitor-audit/logs.png) · [0.9.11 离线试装](evidence/visitor-audit/release.txt)
- [x] 0.9.12-preview 在 SQLite 和 MariaDB 用真实 SMTP 复测同一 IP 下的两个独立会话可先后验证同一邮箱。待确认的新申请继续计入邮箱及 IP 限额，已确认的申请仍计入全站限额。[SQLite HTTP](evidence/verified-quota/sqlite-http.txt) · [MariaDB HTTP](evidence/verified-quota/mariadb-http.txt) · [SQLite 存储](evidence/verified-quota/sqlite-storage.txt) · [MariaDB 存储](evidence/verified-quota/mariadb-storage.txt) · [本版离线试装](evidence/verified-quota/release.txt)
- [x] Typecho 1.3.0 默认主题使用原生表单、反垃圾保护和原生错误页。实测发信、跨会话确认及原浏览器重发入待审，缺令牌或关闭反垃圾保护时无发信预留。NekoEcho 既有评论流程独立复测。[原生主题](evidence/native-theme/default-http.txt) · [NekoEcho](evidence/native-theme/nekoecho-http.txt)
- [x] 默认主题原生错误页复测中性的首次发送、待确认和限额文案。原生简约邮件与 NekoEcho 卡片分别实发，HTML 与纯文本使用同一确认入口。[原生主题](evidence/neutral-style/default-http.txt) · [NekoEcho](evidence/neutral-style/nekoecho-http.txt) · [简约邮件预览](evidence/neutral-style/native-mail.png)
- [x] NekoEcho 与原生主题的验证邮件均实发，校验 HTML 项目署名链接和纯文本项目地址。[原生主题](evidence/email-attribution/native-http.txt) · [NekoEcho](evidence/email-attribution/nekoecho-http.txt)
- [ ] 负责人生产上线和旧插件处置决定。

发行状态为可安装预览。SQLite 基线含批准版 NekoEcho 及直连 HTTPS。MariaDB 扩展实测 Typecho 1.3.0、PHP 8.5.2 和 MariaDB 12.0.2，细项及尚未验证的组合见兼容报告。正式站需启用固定 HTTPS URL 和正确 SMTP。正式部署由负责人决定。
