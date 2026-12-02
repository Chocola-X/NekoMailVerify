# 0.9.3-preview 交付清单

- [x] 插件独立目录、Typecho 生命周期、源码、README 和 CHANGELOG。
- [x] PHPMailer v7.3.0 源码及 LGPL 2.1 许可证，隔离命名空间。
- [x] 固定临时域名快照及 CC0 许可证，离线查询。
- [x] 已批准的 NekoEcho 门禁修复，隔离 Chromium、SMTP、HTTPS 和多 worker 实测。
- [x] 隔离试装 ZIP，见 [安装验收](evidence/release-smoke.txt)、[ZIP HTTP 复测](evidence/release-http.txt) 与 [ZIP 浏览器复测](evidence/release-browser.json)。
- [x] 隔离目标环境 P0 实测覆盖，见 [验收矩阵](TEST_REPORT.md)。
- [ ] 负责人生产上线和旧插件处置决定。

发行状态为可安装预览。隔离试装和验收完成，正式发布仍需负责人确认。支持范围为隔离验证过的 Typecho 1.3.0、PHP 8.5.2、PDO SQLite、批准版 NekoEcho。直连 HTTPS 已实测，不解析客户端转发头。当前仅 SMTP 实际投递，不启用可选 DNS 预检。目标站点仍需使用固定 HTTPS URL 和正确 SMTP，由负责人决定部署。现有评论、主题机制和其它插件未由安装包修改。
