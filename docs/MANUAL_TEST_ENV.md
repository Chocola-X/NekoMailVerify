# 本地手动测试环境

本机独立 Typecho 站点使用新 SQLite 数据库和 NekoEcho 主题副本，同时启用 NekoMailVerify 及 CommentNotifier。邮件集中到本机 Mailpit，仅接收 .test 地址。

| 入口 | 地址 |
|---|---|
| 测试文章 | [评论邮箱验证测试文章](http://127.0.0.1:18670/archives/1/) |
| 管理后台 | [Typecho 后台](http://127.0.0.1:18670/admin/) |
| 本地收件箱 | [Mailpit](http://127.0.0.2:18671/) |

后台测试账号为 testadmin，密码为 Nmv-Test-Admin!27。管理员邮箱为 owner@example.test。收件箱可直接查看所有本地测试邮件。

SMTP 已预填。主机 127.0.0.1，端口 18672，SMTP 用户名和密码均为 fixture，发件地址 sender@example.test。测试站显式启用环回 HTTP 与本地明文 SMTP 例外。此设置只用于隔离副本。

1. 用未登录的浏览器窗口打开测试文章，填写 tester@example.test 并提交评论。应出现已发送验证邮件提示，草稿保留。
2. 到 Mailpit 打开验证邮件。若要验证跨设备行为，把邮件链接复制到另一个浏览器或独立配置文件打开，点击「确认邮箱」。
3. 回到最初的评论页面，手动再点一次发送。评论应进入待审核。可在后台评论管理查看，Mailpit 还会收到发给 owner@example.test 的通知。
4. 要在同一天继续测试其它邮箱，可调高测试站的单 IP 额度，并换一个未验证的 .test 邮箱。

从插件目录运行 `bash tests/manual/start.sh --foreground` 启动；另开终端运行 `bash tests/manual/stop.sh` 停止。停止保留评论、设置和收件箱。Mailpit 版本固定为 v1.34.1，启动脚本校验官方 Linux amd64 发布包。服务和数据都位于插件的测试目录。本地验证使用 `python tests/manual/smoke.py`，该命令要求收件箱和发送额度表为空，执行后还原初始数据。
