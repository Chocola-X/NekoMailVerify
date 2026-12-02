# M4 真实浏览器与滑动续期

Chromium 144 使用相互隔离的桌面和移动视口上下文，从 SMTP 收件器打开确认链接。第一次 POST 保留原回复和正文，手机主动 POST 只授权桌面，桌面手动再提交才入库。一次正常评论复用原 Guard、POST、重定向及原主题局部更新。真实 Chromium 的同源表单在 no-referrer 下发送 Origin null，服务端接受浏览器同源 Fetch Metadata 并仍强制验证独立 Cookie 绑定的 CSRF。

原浏览器首次成功评论会升级 Cookie。续期提示为有时限、绑定浏览器哈希、由站点密钥认证的独立提示，仅用于节流。没有 Cookie 时提前返回，提示有效的普通访问在读到业务表之前返回。达到续期条件时，SQLite 事务只延长仍有效且获域名政策允许的绑定。短提示最多延迟一分钟，成功评论可直接升级。浏览器可自行限制所请求的 3650 天 Cookie。没有到达 PHP 的缓存响应不续期。

- [浏览器请求记录](evidence/m4/browser.json)
- [独立移动视口确认页](evidence/m4/m4-confirm.png)
- [真实发信后的原主题提示](evidence/m4/m4-request.png)
- [四 worker 续期及撤销测试](evidence/m4/lifecycle.txt)

运行 `python tests/m4.py` 和 `node tests/m4-browser.mjs`。同一 HTTP 测试站用 PDO SQLite，确认设备是独立 Chromium context。
