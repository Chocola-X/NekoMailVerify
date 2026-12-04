# M3 邮件与跨设备确认

原评论 POST 通过现有匿名守卫和评论校验后，SQLite 以 `BEGIN IMMEDIATE` 序列化去重、三维滚动窗口和挑战预留。SMTP 在提交之后运行。网络超时或失联后的不明结果保留有效链接且不会自动重发，明确失败也占用额度。IPv4-mapped 归一为 IPv4，IPv6 按 /64。仅使用 REMOTE_ADDR。独立本地 HTTP 环境需显式定义 `NMV_ISOLATED_HTTP` 并从环回访问。

确认邮件将验证令牌放在 URL fragment，浏览器脚本把令牌转入确认表单并清除地址栏 fragment。确认页由用户主动 POST，默认没有外站资源。管理员可配置由浏览器加载的外站背景图，图片请求不发送 Referer 或验证令牌。GET 和 HEAD 不消费令牌。确认 Cookie 与评论凭证分开。POST 校验 Cookie 绑定的 CSRF，并校验存在的 Origin，随后在同一事务消费令牌、重查封禁与域名、只授权原申请浏览器。用户清除原凭证后需要重新申请。

SMTP 密码可由站点负责人通过 `NMV_SMTP_PASSWORD` 注入。发送依赖按需加载隔离命名空间的 PHPMailer。默认连接预算 10 秒，SMTP 命令和读取使用 14 秒单调时钟预算。实际 DNS 解析和底层 TLS 握手边界继续在 M6 验证。该阶段选择关闭 DNS 预检查，使用 SMTP 单次投递和三维额度。初次无凭证的并发独立标签页无法通过服务端识别为同一浏览器，仍由邮箱、网络和全站额度兜底。

隔离证据为 [四 worker HTTP 和真实 SMTP](evidence/m3/http-smtp.txt)。确认测试使用两个独立 HTTP Cookie jar，真实浏览器流程在 M4 继续验证。
