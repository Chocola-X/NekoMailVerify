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
