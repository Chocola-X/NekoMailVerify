# M0 环境与基线

## 本地目标环境

- Typecho 1.3.0，网站仓库 HEAD `b8580d8`。NekoEcho 文件标注 1.0.0，主题 HEAD `225e908b96bec922d21f507d4a1ac2a87dd77e1a`。EmailVerifyer 1.0.0、CommentFilter 1.2.1、CommentNotifier 1.7.0 均在本地。
- Nginx 1.30.1 和 PHP-FPM 8.5.2。CLI 同为 8.5.2，提供 PDO SQLite、OpenSSL、curl、mbstring、dom、pcntl、OPcache，未加载 intl、PDO MySQL 或 PDO PostgreSQL。CLI 启动有 libpcre2 版本信息提示，实测请求仍可执行。
- `Pdo_SQLite`，前缀 `typecho_`。隔离 PHP PDO SQLite 3.50.4 已实测事务回滚及邮箱索引命中。尚无 NMV 表、写竞争计划或驱动支持声明。
- `http://127.6.6.6/` 返回 200，站点在根路径，rewrite 开启。该地址 443 未监听，Nginx 本地站点直接交给 PHP-FPM，无独立反代测试。Typecho `Request.php:461` 同时识别转发协议头，生产可信代理边界待验证。
- 通过只读 SQLite 查询读取启用清单、主题与评论选项。启用 Sitemap、CommentFilter、Links、VisitorLoggerPro、NekoLogin、EmailVerifyer，CommentNotifier 未启用。数据库中 `Widget_Feedback:comment` 先注册 CommentFilter（0），再注册 EmailVerifyer（0.001）。NekoEcho 在 Archive 初始化时注册同一个评论过滤器（`var/Widget/Archive.php:669–677`，`includes/theme-comment-guard.php:11–33`），权重按 `var/Typecho/Plugin.php:395–426` 排序。由上述注册数据推得目标站点主题过滤器通常在两个插件之后。目标站点未发送评论 POST；实际顺序需按隔离测试结果标注。
- 受保护树摘要在 [protected-tree.sha256](evidence/protected-tree.sha256)。原始逐文件清单只保存在忽略提交的测试目录，可用 `bash tests/protected-hashes.sh` 重算。
- NekoEcho `comments.php:55–95` 渲染表单及隐藏字段，`assets/js/common.js:2426–2447,2523–2570,2609–2690,2781–2850` 处理提交、Guard、错误与局部更新。CommentGuard 及清洗在 `includes/theme-comment-sanitize.php:11–49`。EmailVerifyer 的后台参考为 `panel.php:90–151`、`Action.php:29–68`；CommentNotifier 在 `Plugin.php:16–21` 直接加载 PHPMailer，`44–49` 注册完成及审核 Hook，`357–411` 选择通知对象，`446–498` 发送 SMTP。

## 隔离方法

从新插件目录运行 `bash tests/setup.sh`。该脚本使用本地安装器创建全新 SQLite 库和配置，复制实际核心、主题运行文件和 CommentNotifier。排除主题历史、参考目录及构建依赖。预置两篇测试文章、测试父评论及 `example.test` 邮箱。CommentNotifier 在副本内启用并同步发送到本机 SMTP 收件器。真实站点的旧插件及配置只读参考，副本没有加载 EmailVerifyer、CommentFilter 或其外部服务。副本启用审核、邮件必填、回复与来源检查。主题运行所需的 views 字段依照目标站点结构预置。

分别执行以下命令启动测试服务。

```sh
python tests/smtp.py
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:18660 -t tests/.runtime/site tests/router.php
chromium --headless --no-proxy-server '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1' --disable-background-networking --disable-gpu --disable-dev-shm-usage --remote-debugging-address=127.0.0.1 --remote-debugging-port=18662 --user-data-dir="$PWD/tests/.runtime/chromium" about:blank
```

浏览器 Chromium 144.0.7559.132，使用 Node 24.8.0 CDP 脚本。SMTP 使用 Python 3.13.7，只监听回环，拒收非 .test 地址，仅记录测试信封收件人。基线运行 `node tests/browser.mjs baseline` 和 `bash tests/accounts.sh`，再查询独立库的评论行。重复基线前使用全新副本或清理先前的测试评论，避免触发核心原有间隔。

## 实际基线

- 单次桌面浏览器点击后依次请求现有 Guard GET、评论 POST、POST 302 跟随 GET、局部刷新 GET。SQLite 新增一条 waiting 回复，parent 为 1，提交的邮箱 `Guest@Example.test` 保持大小写，脚本标签及内部测试标记已被清洗。待审评论为站长邮箱产生一封测试通知。见 [浏览器证据](evidence/m0-browser-baseline.json)、[评论及账号结果](evidence/m0-accounts.txt)、[SMTP 信封](evidence/m0-smtp.txt)。
- 两个隔离账号经真实登录路由获取会话后提交。管理员入库 `owner@example.test`、authorId 1、approved；普通账户入库 `member@example.test`、authorId 2、waiting。请求中的替代邮箱未入库。与 `var/Widget/User.php:92–117,266` 和 `var/Widget/Feedback.php:204–229` 相符。后续豁免需同时校验 Typecho 登录状态、管理员角色及账户邮箱，保持普通账号认证要求。
- 隔离副本首页和文章各连续请求 10 次。TTFB 中位数 5.71 和 66.17 ms，p95（最近秩）6.63 和 89.42 ms。Chrome 单次文章导航 57.99 ms，Guard 及两次文章 GET 的浏览器计时见 JSON。匿名 Guard 4 读 0 写，首次评论 POST 14 读 2 写，分别约 0.58 和 66.72 ms SQL，进程分配口径 PHP 峰值均 2 MiB。文章无 Cookie 样本每次含视图计数写入。跟随重定向链的状态以 Chromium 记录为准，旧版服务器探针对 POST 302 记录默认 200。见 [Curl 原始样本](evidence/m0-ttfb.txt)、[页面 SQL 与内存](evidence/m0-pages-server.jsonl)、[评论 SQL 与内存](evidence/m0-comment-server.jsonl)。
- 这是本地开发服务器和受控 SMTP 的 M0 样本。浏览器样本量为 1，主题第三方域名由 Chromium DNS 规则隔离。FPM worker 占用、OPcache 冷热、TLS 和产品启用 A/B 均无此阶段实测数据。

## 兼容矩阵草案

| 组合 | 状态 |
|---|---|
| Typecho 1.3.0 / PHP 8.5.2 / PDO SQLite / NekoEcho | 隔离基线已测，插件门禁执行中 |
| 既有审核和 CommentNotifier 同步 SMTP | 隔离基线已测，插件共存需 M1 及后续复测 |
| 现有 CommentFilter 与 EmailVerifyer 同时启用 | 已核对本机注册，完整共存待测 |
| 其他主题或数据库、HTTPS、可信代理、子目录 | 待验证 |

## M3–M7 复测入口

首次从源码准备产品副本使用 `bash tests/setup.sh` 和 `bash tests/prepare-product.sh`。后一个脚本只在隔离配置加入环回 HTTP 和虚构 SMTP 凭据。启动本节上文的隔离站、SMTP 和 Chromium 后，`tests/m3.py` 会经真实后台启用插件并配置隔离 SMTP。依次可运行 `tests/m4.py`、`tests/m4-browser.mjs`、`tests/m5.py`。复用副本时使用测试报告对应的隔离数据条件，逐个执行会写同一测试库的脚本。

TLS 与 FPM 复测先运行 `bash tests/setup-tls.sh`，按生成的本地配置启动 nginx、php-fpm、`python tests/smtp.py --tls` 和 `python tests/smtp.py --starttls`。不关联原站配置或监听端口。用 `python tests/https-fpm.py`、`python tests/https-fpm.py --starttls` 和 `python tests/fpm-load.py` 复测。可离线安装 ZIP 由 `bash tests/package.sh` 生成，`bash tests/release-smoke.sh` 及追加 `alternate_` 前缀的同一命令在新库验收。
