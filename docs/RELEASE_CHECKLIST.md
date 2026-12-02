# 0.9.7-preview 交付清单

- [x] 插件独立目录、Typecho 生命周期、源码、README 和 CHANGELOG。
- [x] PHPMailer v7.3.0 源码及 LGPL 2.1 许可证，隔离命名空间。
- [x] 固定临时域名快照及 CC0 许可证，离线查询。
- [x] 已批准的 NekoEcho 门禁修复，隔离 Chromium、SMTP、HTTPS 和多 worker 实测。
- [x] 隔离试装 ZIP，见 [安装验收](evidence/release-smoke.txt)、[ZIP HTTP 复测](evidence/release-http.txt) 与 [ZIP 浏览器复测](evidence/release-browser.json)。
- [x] 隔离目标环境 P0 实测覆盖，见 [验收矩阵](TEST_REPORT.md)。
- [x] MariaDB PDO 与 Mysqli 的隔离 HTTP 流程及备份恢复副本启停，见 [MariaDB 兼容报告](MARIADB_COMPATIBILITY.md)。
- [x] 五秒独占与结果队列、全部插件状态提示、临到期确认、SMTP 并发保护复测，见 [提示与 SMTP 实测](COMMENT_FEEDBACK.md)。
- [ ] 负责人生产上线和旧插件处置决定。

发行状态为可安装预览。SQLite 基线含批准版 NekoEcho 及直连 HTTPS。MariaDB 扩展实测 Typecho 1.3.0、PHP 8.5.2 和 MariaDB 12.0.2，细项及尚未验证的组合见兼容报告。正式站需启用固定 HTTPS URL 和正确 SMTP。正式部署由负责人决定。
