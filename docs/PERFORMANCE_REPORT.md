# M6 性能记录

环境为 Typecho 1.3.0、PDO SQLite 3.50.4、PHP 8.5.2，隔离回环。A/B 使用同一数据库和主题，真实后台停用及重新启用插件，保留原 CommentNotifier。PHP 多 worker 开发服务器实测，OPcache CLI 默认关闭。样本见 [原始测量](evidence/m6/performance.jsonl)。

用 `python tests/instrument.py` 只在隔离产品副本观察 SQL 和索引加载，用 `python tests/performance.py` 执行。用 curl 采集页面 TTFB，每组 24 次，预热 3 次。PHP 请求侧通过 getrusage、hrtime、峰值已分配内存记录 CPU、wall time 和 SQL。评论阶段每组少量样本，评论延迟字段包含先发 Guard 的总链路。SQL 记录区分 Typecho 和插件。fixture 开启 4 个额外 PHP worker，部分请求也由父进程处理。

- 停用和启用的普通游客首页、文章新增业务表 SQL 均为 0，未加载邮件库或域名索引。不需要续期的已授权访问同样为 0。普通页面 TTFB 的变化以实测原始样本为准。
- 正常已授权评论的插件读为 1，写为 0，未加载本插件邮件库。域名索引实测约 1.05 MiB。Chromium 原评论请求链与 M0 基线一致。
- SMTP 最终响应延迟 17 秒时，原 POST 约 14.35 秒进入未知状态，保留已占用额度。同时发 15 个首页请求，普通访问执行在其他进程，数据见原表。真实外部 DNS 解析器和所有 TLS 延迟组合未覆盖。
- 独立 Nginx/PHP-FPM 四 worker TLS 测得完整评论流程和 FPM 池状态。HTTPS 测试池不作为上述 CLI A/B 样本。见 [TLS 与 FPM](evidence/m6/https-fpm.txt)。

SQLite 文件、记录数、TTFB 分位数、CPU、堆内存、SQL 次数和耗时见原始测量。没有在真实站点、真实邮件服务、热 FPM OPcache A/B 或高并发长期负载上验证性能。统计样本量和模型不足以估计生产尾延迟。
