# M6 性能记录

0.9.7-preview 在同一隔离 FPM 池实测了两槽并发保护，四个慢申请中两次发信、两次返回繁忙，普通访客在 SMTP 完成前获得响应。[本轮实测](COMMENT_FEEDBACK.md)

0.9.6-preview 增补了 MariaDB 的热路径 A/B 访问与业务 SQL 计数。环境、样本和测量边界见 [MariaDB 兼容实测](MARIADB_COMPATIBILITY.md)。

环境为 Typecho 1.3.0、PDO SQLite 3.50.4、PHP 8.5.2，隔离回环。A/B 使用同一数据库和主题，真实后台停用及重新启用插件，保留原 CommentNotifier。PHP 多 worker 开发服务器实测，OPcache CLI 默认关闭。样本见 [原始测量](evidence/m6/performance.jsonl)。

用 `python tests/instrument.py` 只在隔离产品副本观察 SQL 和索引加载，用 `python tests/performance.py` 执行。用 curl 采集页面 TTFB，每组 24 次，预热 3 次。PHP 请求侧通过 getrusage、hrtime、峰值已分配内存记录 CPU、wall time 和 SQL。评论阶段每组少量样本，评论延迟字段包含先发 Guard 的总链路。SQL 记录区分 Typecho 和插件。fixture 开启 4 个额外 PHP worker，部分请求也由父进程处理。

- 停用和启用的普通游客首页、文章新增业务表 SQL 均为 0，未加载邮件库或域名索引。不需要续期的已授权访问同样为 0。普通页面 TTFB 的变化以实测原始样本为准。
- 正常已授权评论的插件读为 1，写为 0，未加载本插件邮件库。域名索引实测约 1.05 MiB。Chromium 原评论请求链与 M0 基线一致。
- SMTP 最终响应延迟 17 秒时，原 POST 约 14.35 秒进入未知状态，保留已占用额度。同时发 15 个首页请求，普通访问执行在其他进程，数据见原表。真实外部 DNS 解析器和所有 TLS 延迟组合未覆盖。
- 独立 Nginx/PHP-FPM 四 worker TLS 测得完整评论流程和 FPM 池状态。HTTPS 测试池不作为上述 CLI A/B 样本。另做 FPM OPcache 冷/热测试，停用/启用首次首页为 179.23/162.11 ms，24 次热首页的 p50/p95 分别为 9.57/14.62 ms 和 8.94/12.96 ms。四次 TLS SMTP 都等待最终应答时，四个 FPM worker 全满，普通首页 TTFB 为 14,374.56 ms。同步发送有明确容量代价。见 [FPM 样本](evidence/m6/fpm-load.txt)。

SQLite 文件、记录数、TTFB 分位数、CPU、堆内存、SQL 次数和耗时见原始测量。原普通与获准评论在暂时隔离 CommentNotifier 后，通过进程观察器看到零 IP connect 和 getaddrinfo 调用；首次申请 SMTP 可被捕获。见 [连接证据](evidence/m6/network.txt)。没有在真实站点、真实邮件服务或长期生产负载上测量。统计样本量和模型不足以估计生产尾延迟。
