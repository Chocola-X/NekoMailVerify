# M2 准入内核实测

在 [环境说明](ENVIRONMENT.md) 的副本中，保留批准后的 NekoEcho 和 CommentNotifier，停用 M1 探针，将插件的 `Plugin.php`、`Action.php`、`panel.php`、`src`、`data` 复制到副本插件目录。经 Typecho 后台执行启用，然后从源码目录运行。

```sh
python tests/m2.py
php tests/storage.php
```

- 实际看到未知、伪造凭证、不同邮箱、被撤销、被封禁、数据库不可用均返回 403，评论和通知增量为零。合法授权与服务端确认的管理员本人邮箱进入正常评论流程。普通登录账户没有管理员豁免。
- 实际后台测试中，普通账号和错误 CSRF 被拒绝。撤销单个授权保留另一浏览器的授权，封禁取消余下的挑战，解封后原授权仍无效。经后台停用和重新启用，路由恢复，已取消的挑战和撤销状态保留。
- 查询计划通过邮箱唯一键、邮箱和浏览器复合键、浏览器凭证主键完成一次联接。独立 SQLite 验证非默认前缀、重复迁移、域名优先级及离线名单加载。完整跨设备授权链、多 worker 并发确认、发行候选性能和其他数据库未在本阶段执行。

[HTTP 实测](evidence/m2/http.txt) · [SQLite 查询计划及域名用例](evidence/m2/sqlite.txt) · [安全模型与迁移](SECURITY_MODEL.md)
