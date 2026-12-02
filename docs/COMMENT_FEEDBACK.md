# 评论提示与 SMTP 复测

0.9.7-preview 的主题门禁已通过。主题变更限于 NekoEcho 的 `assets/js/common.js`。既有 `NekoEcho:` 自定义对白独占 5 秒，屏蔽失焦、悬停和提交中等普通提示。期间收到的后续结果按顺序显示，连续重复的等待项合并。随后恢复普通提示。PJAX 切换文章时清除旧文章的等待项。原 CommentGuard、评论清洗、评论入口和请求数沿用原链路。

## 主题与插件升级

同一次升级中，在 Typecho 停用插件，备份数据库、更新插件并启用以迁移表结构，再更新主题文件及刷新静态资源缓存。插件 ZIP 内包含两种基线的补丁，按实际主题版本选择一个。应用前在 NekoEcho 主题目录运行 `patch --dry-run -p1 < /path/to/patch`，核对预期改动后去掉 `--dry-run` 运行。

| 当前主题文件 | 补丁 | 更新前 SHA-256 |
| --- | --- | --- |
| 已应用之前的 10 秒版本 | [从已批准版本升级](theme/nekoecho-approved-10s.patch) | `5578b5c3784fd3fb681d8504ee030cd829104cf2e9466ced3e25af6060df7462` |
| NekoEcho 提交 `225e908` 的原版 | [从原版升级](theme/nekoecho-225e908.patch) | `1fa037a1d589e9a9b564adf5783f1199dc20e3ddd494281d9785cc3ec086eba1` |

两个补丁产出相同主题文件，SHA-256 为 `e35e27f6511b0086ae0661c6b9587463c7f46bf6ff5b1094752051bddcb395e8`。二次开发的主题需按差异人工合并。

## 可核对行为

- 分别计算邮箱、IP 或 IPv6 /64、全站当前滚动窗口里还能消耗一封的时间。当前上限为 N 时，取最近第 N 次预留的时间加窗口。多项同时命中时告知范围，并按最晚解除的一项显示时间，向上取整到分钟。预留记录更新后重试时间也可能变化。
- SMTP 明确失败和发送结果不明均占发送额度。明确失败后按剩余额度给出指引。结果不明时提示查收邮件，挑战有效期间不重发。评论验证 SMTP 默认两个并发位。事务内保留位置，提交后发送，完成时释放。位置与挑战状态独立，确认、撤销或封禁不会提前释放。忙时不生成挑战或消耗额度。
- 发信位置的租约在 30 秒后回收，长于实测约 14 秒的 SMTP I/O 预算。PHP 进程终止时租约会到期。系统解析器或进程异常停顿超过租约时，活跃连接短时可能超过配置。
- 待验证 Cookie 比挑战期限长七天。确认仍检查原挑战期限，宽限只增加原浏览器回来领取长期 Cookie 的时间。旧版已发出的短 Cookie 可在仍有效时通过原浏览器重复提交补发宽限。跨设备确认仍只授权原浏览器。

## 复测命令和证据

| 用例 | 实际证据 |
| --- | --- |
| Chromium 独立会话，真实评论和测试 SMTP | `node tests/m4-browser.mjs --messages --screenshots`。完整呈现首次验证、待确认、邮箱/IP/全站/并存限额、发送中、发送结果不明及重复提交、明确失败后的两种额度状态、繁忙、域名拒绝、封禁、服务异常及缺少有效邮箱。[完整对白](evidence/comment-feedback/messages.json) · [繁忙截图](evidence/comment-feedback/smtp-busy.png) |
| 五秒保护、后续失败与成功、临到期确认 | `node tests/m4-browser.mjs --dialogue-gate`。Ctrl+Enter 收到后续域名拒绝，独立移动视口会话确认，原浏览器重发进入待审。首条、拒绝、成功依次完整呈现，普通对白恢复，PJAX 跳转时清除待处理结果。浏览器实测待验证 Cookie 与期限相差约七天，挑战剩余三秒时确认，原浏览器重发后 Cookie 升级。[浏览器时序及请求](evidence/comment-feedback/dialogue.json) |
| HTTPS、隔离 FPM 四 worker、慢 TLS SMTP | `python tests/fpm-load.py`。四个并发申请中两个进入 SMTP 并取得结果不明，两个收到繁忙且不占额度。发信仍在进行时普通页面 TTFB 约 28 毫秒。测量为回环环境。[实测](evidence/comment-feedback/fpm-load.txt) |
| SQLite 与 MariaDB 12.0.2 | `python tests/m3.py`，并带 `NMV_TEST_MARIADB=1` 复测同一用例。SQLite、MariaDB PDO 与 Mysqli 均通过真实 HTTP。两库的 `tests/m6-extra.php` 验证精确退限边界、确认与发信位置互不干扰、清理和授权状态。[SQLite HTTP](evidence/comment-feedback/http-sqlite.txt) · [MariaDB PDO HTTP](evidence/comment-feedback/http-maria.txt) · [MariaDB Mysqli HTTP](evidence/comment-feedback/http-mysqli.txt) · [SQLite 存储](evidence/comment-feedback/storage-sqlite.txt) · [MariaDB 存储](evidence/comment-feedback/storage-mariadb.txt) |
| 升级与试装 | 隔离 MariaDB 从 schema 4 升级到 5，评论和授权数量保持一致（前后两列依次是版本、评论数、授权数）。SQLite 使用发行 ZIP 验证两个表前缀及启停和备份恢复。[MariaDB](evidence/comment-feedback/mariadb-migration.tsv) · [SQLite](evidence/comment-feedback/release-smoke.txt) |

SQLite 与 MariaDB 查询计划均使用既有邮箱时间索引和新增 SMTP 活动位置索引。运行测试前参照 [环境说明](ENVIRONMENT.md) 启动 PHP 副本、回环 SMTP 和 Chromium。HTTPS/FPM 使用 `bash tests/setup-tls.sh` 生成隔离配置。合成站点关闭核心评论间隔，单独测量插件配额。MariaDB 环境见 [MariaDB 兼容实测](MARIADB_COMPATIBILITY.md)。
