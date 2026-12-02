# NekoEcho 评论交互修改审核

**历史门禁：BLOCKED — OWNER APPROVAL REQUIRED**

2026-12-02，负责人已批准单文件修复，并明确现有 `NekoEcho:` 接口统一独占 10 秒。实际行为和复测证据见 [兼容报告](THEME_COMPATIBILITY.md#负责人批准后的复测)。

M1 在原样复制的 NekoEcho 和 Typecho 上失败。需要负责人批准限定在 NekoEcho `assets/js/common.js` 的通用评论交互修复，之后重跑 M1。本段记录修改前的情况。

## 复现及原因

1. 从原文章进入嵌套回复，光标位于正文框，填好内容后点击发送。真实评论 Hook 抛出带 `NekoEcho:` 前缀的 403，Chrome 接受由失败响应设置的测试 Cookie。POST TTFB 7.45 ms，浏览器在导航后 1326 ms 开始呈现服务端提示，1396 ms 被失焦提示覆盖。打字机只来得及画出「门禁实」。先让失焦提示执行完再提交时，完整服务端消息可显示。具体计时取自同一页面的 `performance.now()`。见 [正常点击抓包](evidence/m1-rejection.json)、[正常点击截图](evidence/rejection.png)、[对照](evidence/m1-calm.json)。
2. 同一表单在 Chromium 测试网络延迟 450 ms 时，间隔 120 ms 连续点两次发送。两个 Guard GET 均成功，两个评论 POST 均通过主题过滤而到达实验 Hook。两个 POST 都未带实验浏览器凭证，之后各收到 403。实验没有产生邮件或评论。正式协议中额度和事务仍需保证安全。首次请求无浏览器凭证，服务器不能仅凭两个合法请求准确判定同一浏览器。见 [双击抓包](evidence/m1-double-click.json)、[服务器入口记录](evidence/m1-hook.jsonl)。
3. 源码位于 NekoEcho `assets/js/common.js:15–57`（新对白会取消上一次动画）、`2289–2299`（失焦安排 100 ms 后写入对白，按钮悬停也会写入）、`2426–2447`（发送按钮、表单提交和 Ctrl+Enter 共用入口）、`2781–2797`（等待 Guard 之后才锁定提交）、`2814–2845`（结果提示、成功后局部刷新及 finally 恢复）。服务端对应 `var/Widget/Feedback.php:250–277`、`var/Typecho/Common.php:222–250`、主题 `includes/theme-comment-sanitize.php:11–49`。

## 最小修改与接口

仅修改 NekoEcho `assets/js/common.js`。

- 调整现有 `NekoCommentSubmit.submitForm(form)` 的锁定范围。在本地表单验证通过后、调用 `ensureCommentGuard(form)` 前同步占用同一表单的提交锁。把 Guard、入口解析和 POST 放入同一 `try/finally`，确保 Guard 失败、URL 无效、HTTP 异常、网络异常或成功后均释放锁、恢复表单。保持 Guard 先于 POST，继续使用原 URL、请求头、同源 Cookie、FormData、parent、清洗、审核和通知。失败分支在任何 reset、取消回复或局部刷新前返回。
- 在现有评论对白调用附近加入主题内部的提示优先级。启动提交时取消该表单待执行的失焦提示。提交中和结果显示后，失焦或悬停的引导提示让位于当前提交结果，至少等打字机完整显示并留出可读时间，或等用户主动继续编辑/再次提交。错误显示由现有 `say()` 与 `formatServerErrorMessage()` 处理，保留当前前缀和通用错误文案。若把优先级逻辑集中到 `TypeWriter`，通过主题内部可选参数传递，默认兼容其他调用点。优先使用评论区域内部逻辑，避免全站提示行为变化。
- 状态绑定到当前表单。PJAX 及评论区局部替换后初始化新表单，旧表单的定时回调发现节点脱离时退出。移动端点击、Ctrl+Enter 和鼠标入口复用同一锁。无插件专用前台接口、业务字段或资源。

预期时序为本地验证 → 同步锁定并取消旧引导 → 原 Guard GET → 原评论 POST → 服务器合法性、Guard、清洗、准入 → 失败时在现有 Galgame 对话显示结果并恢复按钮，成功时走原评论刷新。手机确认仍属于后续独立协议。

## 已试方案与备选

- 原生 Typecho 异常和 Cookie 能完成服务端拒绝与载体传递，快速响应仍会被客户端覆盖。提前失焦的对照只能证明解析链可工作，正常填写流程仍会失败。
- 人工延迟 403 依赖浏览器调度、鼠标和触摸事件顺序、PJAX 状态与网络延迟，也无法阻止 Guard 请求前的重复点击。仅靠服务器额度不能减少重复的 Guard 和评论请求，也不能稳定显示提示。两种做法均不能满足 v2.0。
- 可以先独立为 NekoEcho 提交通用修复，合入后以相同代码重跑 M1。另一条路线是由负责人调整需求基线并定义新的验收标准。继续采用当前基线时，本项目停在 M1。

## 重现、验收和回滚

1. 按 [M0 环境说明](ENVIRONMENT.md) 启动隔离副本、SMTP 和 Chromium。以下命令从新插件目录执行。确认副本只有预置父评论或先在副本中清理先前用例，保持核心评论间隔配置。记录 SMTP 信封计数。
2. 将 `tests/probe/Plugin.php` 放入副本 `tests/.runtime/site/usr/plugins/NmvGateProbe/Plugin.php`，从副本站点目录运行 `php ../../enable-probe.php` 注册权重 1 测试 Hook。
3. 运行 `node tests/browser.mjs rejection`、`node tests/browser.mjs calm`、`node tests/browser.mjs race`。脚本通过 Chromium DevTools 记录网络、表单、Cookie 元数据与对白文本，截图在忽略提交的运行目录。服务器 Hook 记录在 `tests/.runtime/gate.jsonl`。
4. 获准后，在隔离副本验证 0–450 ms 网络条件及 Guard 快速成功、失败与超时。点击、双击、Ctrl+Enter、点击与键盘交替、移动端、嵌套回复、PJAX 往返、局部刷新均应保留原安全链。检查一次用户提交只有一个 Guard 和一个 POST，快速拒绝完整可读，按钮恢复、字段及 parent 保留、无重定向或导航，失败 Cookie 后续自动携带。人工确认模拟授权后再提交，检查入库、清洗、审核、通知和两种加载顺序。补测缺失、无效及过期 Guard 与非法评论，验证请求未到达申请逻辑。
5. 回滚批准后的主题改动时，仅还原批准的单文件差异，按部署规则刷新静态缓存，在隔离环境复测原评论提交及守卫。现有实验回滚只需在副本停用实验 Hook（运行 `tests/seed.php` 恢复副本基线配置）或销毁副本。服务器端原代码和数据无需迁移或回滚。
