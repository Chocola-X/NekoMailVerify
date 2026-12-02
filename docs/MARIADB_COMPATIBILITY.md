# MariaDB 兼容实测

0.9.6-preview 将 MariaDB 支持收敛在插件存储层。Typecho 继续处理原评论提交，评论守卫、清洗、审核和确认路由沿用既有实现。

## 数据库与部署

实测环境为 Typecho 1.3.0、PHP 8.5.2、MariaDB 12.0.2（InnoDB、Unix socket）及已批准的 NekoEcho。Typecho 的 `Pdo_Mysql` 和 `Mysqli` 均通过独立 HTTP 流程。两者都要求 PHP 网页进程启用 `pdo_mysql`，插件从 Typecho 的写库配置建立独立 PDO 连接。无需调整原表编码或驱动。插件在当前库按既有表前缀建立八张 InnoDB 表。显式卸载只清理插件表。

MariaDB 建表不能用单个事务回滚。插件按数据库和表前缀串行执行建表，直到所有步骤成功才记录版本。发信预留、消费 Token、封禁、撤销与续期在各自的事务内锁定固定行。锁等待达到两秒后按数据库异常处理。SMTP 在事务提交后执行。

## 实测结果

| 场景 | 结果与证据 |
| --- | --- |
| 用户的 `typecho_backup.sql` | 原始 MariaDB 11.8.10 dump 恢复到本机 12.0.2 独立库。用 Typecho 生命周期启用新插件、停用 EmailVerifyer，再停用及重启新插件。新插件备注保留，评论、文章、用户和旧缓存表校验值一致，原 SQL 文件哈希一致。仅通过 CLI 检查该副本，测试邮件使用另一个全新合成站点。[证据](evidence/mariadb/backup-replay.txt) |
| 原评论与确认 | 两个 Typecho 适配器各自完成首次 403 和 Cookie、受控 SMTP、并行重复申请、跨设备 GET/HEAD 和 GET/POST 验证、四个并行确认仅一个成功、原浏览器再次提交进入待审及 SMTP 不可达。[PDO](evidence/mariadb/http-pdo.txt) · [Mysqli](evidence/mariadb/http-mysqli.txt) |
| 限额、存储与清理 | 滚动窗口、三维限额、授权续期、撤销及重新认证、自定义前缀、重复启用、日志双上限、长设置及 UTF-8 往返通过。邮箱、浏览器绑定及凭证均命中索引。人为持有写锁时等待超时，未创建挑战。[证据](evidence/mariadb/storage.txt) |
| 热路径 | 短时打开隔离服务 SQL 审计，启用与停用各 30 次普通文章访问，均无插件表语句。已授权且无需续期的 30 次访问也为零。10 组已授权评论每组含原 Guard GET 和 POST，各执行 1 条插件表语句。[证据](evidence/mariadb/performance.txt) |
| 离线 ZIP 与 SQLite 回归 | MariaDB 从 ZIP 试装并跑通 HTTP，显式卸载保留评论。SQLite 复测同一 HTTP 发信/确认流程、存储案例和离线 ZIP 的两种前缀试装。[MariaDB](evidence/mariadb/release-mariadb.txt) · [SQLite](evidence/mariadb/release-sqlite.txt) |

本轮 MariaDB 测试聚焦数据库接入和关键业务路径。直连 HTTPS、真实 Chromium 和完整的 SQLite A01–A30 基线见原报告。MariaDB 11.8.10 仅验证其 SQL 备份可在本机 12.0.2 恢复，11.8.10 服务端、Oracle MySQL 以及生产 TCP/TLS/代理链路未实测。本版本不自动搬迁已有 SQLite 插件数据或导入 Hunter 结果。

性能记录的毫秒数是回环 HTTP 完整响应耗时，包含客户端解析和数据库审计开销。每个场景独立启停审计，按业务表和原生 PDO `Execute` 计数。SQLite 的冷、热和慢 SMTP 基线在单独报告中，MariaDB 本轮未重新测量这些项目。

## 复测

从插件目录执行。测试需全新 `nmv_fixture` 库、同名专用账户和一个仅本机可达的 MariaDB Unix socket。账户只需访问该测试库。按 fixture 脚本约定，测试账户在此隔离服务中使用空密码。使用另一个空库并清除合成站点的配置再重新安装，可独立检验两种适配器。

```bash
export NMV_TEST_MARIADB=1
export NMV_MARIADB_SOCKET=/absolute/path/to/isolated-mariadb.sock
export NMV_MARIADB_ADAPTER=Pdo_Mysql # 另一轮使用 Mysqli
bash tests/setup.sh
bash tests/prepare-product.sh
# 在单独终端启动回环 SMTP：
python tests/smtp.py
# 在另一个终端启动 HTTP：
PHP_CLI_SERVER_WORKERS=4 php -d extension=pdo_mysql -d extension=mysqli \
  -S 127.0.0.1:18674 -t tests/.runtime/mariadb-fixture/site tests/mariadb-fixture.php
# 测试：
python tests/m3.py
php -d extension=pdo_mysql -d extension=mysqli tests/m6-extra.php
```
