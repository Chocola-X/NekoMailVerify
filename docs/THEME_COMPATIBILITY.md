# M1 无侵入主题兼容实验

**结论：失败。** 见 [负责人审核计划](THEME_INTEGRATION_PLAN.md)。本次仅用隔离副本复现，两个模拟错误场景均在评论写入前被拦截。

## 已验证

- 使用实际 `Widget_Feedback:comment` Hook，实验权重 1。Typecho 在检查文章、父级和表单字段后进入评论过滤器，NekoEcho 按权重 0 先运行。合法 AJAX 在实验 Hook 中看到已清洗正文 `Fixture browser comment `、实际邮箱 `Guest@Example.test` 和 parent 1。见 [Hook 记录](evidence/m1-hook.jsonl)。
- Typecho 原生 `Widget\Exception` 返回 403 HTML，正文容器包含 `NekoEcho:` 消息，响应无重定向。Chromium 接受失败响应中的 HttpOnly、SameSite=Lax 测试 Cookie，路径为根路径，使用隔离 HTTP。首次拒绝仍保留昵称、邮箱、网址、正文和 parent，发送按钮恢复，原页面未导航。单击新增网络请求为 0，仅产生原有 Guard GET 和评论 POST。见 [快速响应及表单证据](evidence/m1-rejection.json)。
- 预先让表单失焦提示执行完毕的对照实验中，主题完整显示服务端提示。见 [对照抓包](evidence/m1-calm.json)、[对照截图](evidence/calm.png)。
- M1 四个合法实验 POST 均在 INSERT 前中断，实验后的评论表只有预置父评论。SMTP 收件器仍为 M0 留下的两封，M1 增量为零。见 [入库与 SMTP 计数](evidence/m1-side-effects.txt)。

## 阻塞及未完成项

- 正常从回复输入框点发送时，快速 403 的打字机提示被延迟失焦提示抢占。另一个场景中，同一表单的两次点击产生两次 Guard GET 和两次合法 POST，均在无实验 Cookie 的情况下进入 Hook。见 [快速响应](evidence/m1-rejection.json)、[快速响应截图](evidence/rejection.png)、[两次点击](evidence/m1-double-click.json)。
- A02/A17 的 M1 交互要求失败。本轮只记录相关技术部分，不给 A01/A02/A05/A17/A18 标记最终验收通过。非法请求矩阵、带 Cookie 人工重试、Ctrl+Enter、PJAX 往返、局部刷新、独立移动实例、两种实际插件启用顺序和 HTTPS 待负责人审核后恢复验证。
- 受保护树重算与 M0 摘要一致。见 [树摘要](evidence/protected-tree.sha256)。

## 负责人批准后的复测

2026-12-02，负责人明确批准修改 NekoEcho 打字机与提交时序，并要求现有 `NekoEcho:` 自定义返回信息接口统一独占 10 秒。主题仍使用同一前缀，CommentFilter 等现有发送端也适用，无需添加标记。普通对白与未使用该前缀的错误沿用原逻辑。独占期内不显示后来的对白，期满接受下一次对白更新。提交锁提前到原 Guard 请求之前，在所有退出分支释放。PJAX 离开的旧表单也不会在 Guard 返回后继续提交。

| 用例 | 隔离结果 | 证据 |
|---|---|---|
| 快速 403、嵌套回复 | 完整对白可读，表单、parent 和 Cookie 保留，按钮恢复，无导航或额外请求 | [抓包和表单](evidence/m1-approved/rejection.json) |
| 450 ms 延迟，间隔 120 ms 连续点击 | 一次 Guard GET、一条评论 POST | [抓包](evidence/m1-approved/race.json) |
| Ctrl+Enter、390 px 触控模拟 | 都通过原有 Guard 与 POST，保留字段及回复目标 | [键盘](evidence/m1-approved/keyboard.json)、[触控](evidence/m1-approved/mobile.json) |
| 10 秒独占 | 到期前约 450 ms 触发表单提示仍显示原结果；到期后触发新的普通提示即恢复 | [对白实测](evidence/m1-approved/retry.json) |
| 失败后人工模拟原浏览器获准，再点击 | Cookie 自动随 POST 传入；302、局部刷新、数据库 waiting 回复和站长 SMTP 通知均沿用原链路 | [浏览器](evidence/m1-approved/retry.json)、[Hook](evidence/m1-approved/hook.jsonl)、[SQLite](evidence/m1-approved/comments.txt)、[SMTP](evidence/m1-approved/smtp.txt) |
| PJAX 从文章 1 到文章 3 再回文章 1 | 页面不做整页导航，替换后的评论表单仍使用原流程 | [PJAX](evidence/m1-approved/pjax.json) |
| 普通表单、缺失、伪造、过期 Guard、错误父级、空正文、不合法邮箱、蜜罐 | 到达实验准入、评论入库与 SMTP 增量均为零 | [负例](evidence/m1-approved/invalid-posts.txt) |

复测从插件目录执行 `node tests/browser.mjs rejection`、`race`、`keyboard`、`mobile`、`retry` 和 `pjax`，以及 `python tests/rejected-posts.py`。需使用更新后的主题副本并启用实验 Hook。分离运行时避免使用已有待审行导致核心自带评论间隔拦截。唯一受保护源码变更是批准的主题文件，见 [哈希对照](evidence/m1-approved/protected.diff)。本轮为 M1 技术实验。真实邮件确认、真实移动硬件、HTTPS 和完整共存矩阵进入后续验收。
