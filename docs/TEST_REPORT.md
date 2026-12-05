# v2.0 验收证据

0.9.7-preview 的评论提示、五秒结果独占与 SMTP 并发保护见 [专项浏览器和负载复测](COMMENT_FEEDBACK.md)。

0.9.6-preview 的 MariaDB 扩展在两种 Typecho 适配器上单独复测。范围与结果见 [MariaDB 兼容实测](MARIADB_COMPATIBILITY.md)。

目标功能在 Typecho 1.3.0、NekoEcho、PHP 8.5.2、PDO SQLite 上隔离测量。已有主题批准修复。每个编号对应可复核的隔离实测。正式站的 SMTP、反代及既有配置仍由负责人验证和决定。

| 项 | 结果与证据 |
|---|---|
| A01 | 通过，普通表单、缺失/伪造/过期 Guard 与无效评论无法到达前置准入，评论与邮件均零增量。[负例](evidence/m1-approved/invalid-posts.txt) |
| A02 | 通过，真实 SMTP，Chromium 保留草稿与 parent，Cookie 落地，初次 POST 拒绝。[M3](evidence/m3/http-smtp.txt) · [M4](evidence/m4/browser.json) |
| A03 | 通过，四个并发同绑定重复申请复用挑战，一次预留。慢网连续点击仅一组请求。[M3](evidence/m3/http-smtp.txt) · [慢网点击](evidence/m1-approved/race.json) |
| A04 | 通过，GET/HEAD 不授权，独立移动上下文主动确认只授权原浏览器。[M3](evidence/m3/http-smtp.txt) · [M4](evidence/m4/browser.json) |
| A05 | 通过，桌面手动重试走原请求与审核通知。[M4](evidence/m4/browser.json) · [M1 DB](evidence/m1-approved/comments.txt) |
| A06 | 通过，伪造记忆邮箱及随机 Cookie 不放行，确认设备无凭证且不能用原浏览器授权。[M2](evidence/m2/http.txt) · [M3](evidence/m3/http-smtp.txt) |
| A07 | 通过，同一浏览器真实验证两个邮箱，撤销其中一个保留另一绑定。[多邮箱](evidence/m6/race-bindings.txt) |
| A08 | 通过，过期、随机、重用、并发只一次及预扫描测试。[状态用例](evidence/m6/security-state.txt) · [HTTP](evidence/m3/http-smtp.txt) |
| A09 | 通过，实际 SQLite 三维滑动边界及耗尽后原链接确认。[额度](evidence/m6/security-state.txt) |
| A10 | 通过，原 HTTP 多 worker 争用额度及已知失败不退款，慢 SMTP 时其他 worker 仍处理页面和预留已提交。[并发](evidence/m3/http-smtp.txt) · [性能](evidence/m6/performance.jsonl) |
| A11 | 通过，IPv6 /64、IPv4-mapped 归一，转发头不参与真实额度。[归一](evidence/m6/security-state.txt) · [HTTP](evidence/m6/routing.txt) |
| A12 | 通过，SMTP 不可达、延迟最终回复和数据库失败均拒绝并区分状态。[M2](evidence/m2/http.txt) · [M3](evidence/m3/http-smtp.txt) · [超时](evidence/m6/performance.jsonl) |
| A13 | 通过，单项撤销、封禁与解封，再以独立 HTTP 请求竞争确认。封禁后没有有效授权，解封不复活旧链接。[M2](evidence/m2/http.txt) · [竞争](evidence/m6/race-bindings.txt) |
| A14 | 通过，域名边界和黑白优先级及自定义策略同时作用于申请、确认和评论。[规则](evidence/m2/sqlite.txt) · [真实请求](evidence/m6/race-bindings.txt) |
| A15 | 通过，固定 HTTPS 受控源的成功、空、超大、格式错误及 503 均验证，失败字节不变，并行更新锁拒绝竞争。[受控源](evidence/m6/domain-update.txt) · [并发锁](evidence/m5/admin-logs.txt) |
| A16 | 通过，管理员校验、CSRF、转义、30/5/0 分页、筛选和真实总览。[操作](evidence/m5/admin-logs.txt) · [分页](evidence/m6/admin-regression.txt) · [截图](evidence/m5/admin-overview.png) |
| A17 | 通过，原点击、Ctrl+Enter、PJAX、局部刷新、触控及嵌套回复。[兼容报告](THEME_COMPATIBILITY.md) |
| A18 | 通过，真实 CommentNotifier 两种装载顺序，拒绝只发验证邮件，成功保留原通知；隔离测试旧过滤器启停和原审核。[装载](evidence/m6/admin-regression.txt) · [旧插件](evidence/m6/legacy.txt) |
| A19 | 通过本地实际拓扑，根路径 HTTPS、独立子目录非 rewrite 及无可信代理时拒绝伪造头已测。其它反代和主题未声明兼容。[TLS](evidence/m6/https-fpm.txt) · [路径](evidence/m6/routing.txt) |
| A20 | 通过，后台启停、迁移、干净 ZIP 安装、Typecho 自定义前缀和备份恢复实测。[SQLite](evidence/m6/security-state.txt) · [试装](evidence/release-smoke.txt) |
| A21 | 通过，实际管理员、普通账户邮箱及伪造身份。[M2](evidence/m2/http.txt) |
| A22 | 通过隔离输入矩阵，后台转义、SQL 特殊值、CRLF/NUL、CSRF、外部 redirect 参数与令牌哈希检查。[输出](evidence/m5/admin-logs.txt) · [参数](evidence/m6/admin-regression.txt) · [数据库](evidence/m6/security-state.txt) |
| A23 | 通过，真实 Chromium 关闭再启动后保留凭证并发表评论，实际切换到另一环回源地址后仍获准，普通访问可续期。[浏览器](evidence/m6/restart.txt) · [续期](evidence/m4/lifecycle.txt) |
| A24 | 通过，首次升级、四 worker 条件更新及多邮箱绑定位点，过期、被撤销、域名禁用授权未延长。[访问](evidence/m4/lifecycle.txt) · [多邮箱](evidence/m6/security-state.txt) |
| A25 | 通过，普通及有效提示访问均 0 业务查询/写入、0 邮件库、0 索引加载。[A/B](evidence/m6/performance.jsonl) |
| A26 | 通过，浏览器请求数量不变、一次索引读、无新增 SMTP 库加载，并用进程网络观察验证零连接及解析调用。[浏览器](evidence/m4/browser.json) · [A/B](evidence/m6/performance.jsonl) · [连接](evidence/m6/network.txt) |
| A27 | 通过，日志时间与条数及手动清理保留发送预留。[后台](evidence/m5/admin-logs.txt) |
| A28 | 通过，100 次并发受限提交未增加预约，最多新增一条样本，独立运行日志条数限制已测。[压力](evidence/m6/admin-regression.txt) · [日志](evidence/m5/admin-logs.txt) |
| A29 | 通过专项测量，分别覆盖不可达、结果不明、冷/热 FPM 和四 worker 真实 TLS SMTP 饱和；饱和时普通首页延迟约 14.37 秒。[性能报告](PERFORMANCE_REPORT.md) · [原始 FPM](evidence/m6/fpm-load.txt) |
| A30 | 通过，真实确认邮件警告、独立浏览器点击、确认页默认无第三方资源、no-store/no-referrer。[M3](evidence/m3/http-smtp.txt) · [M4](evidence/m4/m4-confirm.png) |

脚本与复现入口在 [环境基线](ENVIRONMENT.md)、各阶段报告和 `tests/`。测试使用环回受控邮件，没有向真实评论者发送。

## 0.9.17-preview 对白复测

在 Typecho 1.3.0、SQLite、四个 PHP CLI worker、Chromium 和本地 SMTP 的隔离站执行以下用例。

- `node tests/m4-browser.mjs --messages --screenshots` 验证 16 项浏览器提示，包含首次申请、待确认、单维与组合限流、邮箱校验和策略拦截、SMTP 发送中、服务繁忙、失败及结果不明。逐项验证说话人显示为 Chocola、完整文字未被截断，提交按钮恢复可用。输出位于 `tests/.runtime/character-copy-dialogues.json`。
- `node tests/m4-browser.mjs --dialogue-gate` 验证普通对白在五秒独占期间暂停，后续拒绝与成功按顺序显示，然后恢复普通对白。实际评论响应为 403、403、302。输出位于 `tests/.runtime/character-copy-gate.json`。
- `python tests/m3.py` 复测真实发信、重复申请、并发确认及额度。切换到 Typecho 默认主题后，`node ../../tests/native-form.mjs` 在 `tests/.runtime` 中验证中性提示和原浏览器重新提交。

## 0.9.18-preview 管理按钮和确认页背景

- `tests/admin-shot.mjs` 在 Chromium 桌面及移动尺寸共完成 29 项界面检查，验证控制台各页没有操作确认复选框，直接点击按钮可写入备注、封禁邮箱和发送 SMTP 测试邮件。截图在 `tests/.runtime/ui-after/`。
- `python tests/m5.py` 复测无复选框字段的管理员 POST，实际发送测试邮件、撤销授权、清理日志并验证匿名和无效 CSRF 请求均被拒绝。
- `python tests/confirmation-background.py` 经 Typecho 设置表单保存外站 HTTPS 和 HTTP 地址，使用独立端口响应受控图片，验证 Chromium 实际显示跨源背景、请求无 Referer、能完成跨会话确认和原浏览器重试。空设置没有图片请求。截图在 `tests/.runtime/confirmation-external-image/`。

## 0.9.19-preview 后台时间显示

`python tests/m5.py` 在隔离 Typecho 站将站点时区从 UTC 切换至 UTC+05:45 和 UTC−03:30，通过真实管理员 HTTP 请求比对总览、域名、邮箱、浏览器授权、日志五页的时间。全部按各自时区偏移渲染，测试结束后恢复原设置。输出位于 `tests/.runtime/typecho-timezone-test.txt`。

## 0.9.20-preview 后台分页和设置

- 在 SQLite 容量实例用 Chromium 验证三个列表默认每页 50 行、移动端布局、带搜索条件及类别跳页、超出末页后定位最后一页。保存为每页 75 行后，25,000 条日志为 334 页，末页 25 条。邮箱操作表单位于列表之前。
- 通过实际设置页面逐项检查 29 个可编辑字段的说明。提交并保存超过旧上限的申请次数、授权期限、续期间隔、SMTP 并发数、日志保留天数，及低于旧下限的 SMTP 超时。独立校验额度窗口、SMTP 端口与连接预算、日志数量、续期小于授权和 Cookie 日期边界。
- 通过 `php tests/m6-extra.php` 复测授权、Cookie 宽限期及发送限流。浏览器脚本、截图与输出位于 `tests/.runtime/volume-5000-MX46n68e/`。
