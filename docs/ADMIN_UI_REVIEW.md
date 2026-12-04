# 0.9.1-preview 控制台界面复测

使用 Typecho 1.3.0 隔离实例、Chromium、1280 px 桌面与 390 px 移动视口。截图使用测试账号和 example.test 数据。

Typecho 的原生容器使用 flex，直接放入的标题、标签、筛选器和正文会并排。现在插件看板在原生外框内使用纵向结构。窄屏表格以带字段名称的记录卡显示，桌面继续使用表格。邮箱行只保留一个可展开的操作区，操作仍须明确确认。设置由 Typecho 原生表单渲染并按 SMTP、额度、续期、日志和域名分组。后台使用 Typecho 原生提示组件。

- [桌面截图总览](evidence/ui/contact-1280.png)
- [移动截图总览](evidence/ui/contact-390.png)
- [完整插件设置](evidence/ui/1280-settings.png) · [手机设置](evidence/ui/390-settings.png)
- [手机邮箱操作](evidence/ui/390-emails-actions.png) · [手机撤销授权](evidence/ui/390-grants-actions.png)
- [封禁提交后的实际状态](evidence/ui/390-confirmed-action.png) · [插件作者字段](evidence/ui/1280-plugins.png)

逐页覆盖总览、邮箱正常/封禁/空状态、浏览器授权、域名查询、SMTP 错误日志、维护、基础设置、确认页和插件清单。各页截图时检测页面无横向溢出。浏览器实际登记备注和封禁测试邮箱，验证了原生操作反馈与筛选结果。原后台 HTTP 回归脚本验证分页、CSRF、输入边界和通知兼容。

重现时先准备隔离站并启用插件，再以该副本内已有有效授权的测试邮箱运行 `node tests/admin-shot.mjs <测试邮箱> after`。原始数据见 [视口记录](evidence/ui/viewport-checks.json) 和 [HTTP 回归](evidence/ui/regression.txt)。

## 0.9.2-preview 域名与维护

域名标签页可启停内置黑名单并维护自定义黑白名单，已有配置保留。两页已按纵向卡片排布。Chromium 在桌面与移动视口逐卡验证顺序及横向溢出。隔离 HTTP 测试覆盖管理员权限、无效输入、开关保存、子域名拦截及常规设置保存后的配置保留。

[桌面域名](evidence/domain-policy/1280-domains.png) · [桌面维护](evidence/domain-policy/1280-tools.png) · [移动域名](evidence/domain-policy/390-domains.png) · [移动维护](evidence/domain-policy/390-tools.png) · [HTTP 复测](evidence/domain-policy/http.txt)

## 0.9.3-preview 宽屏双列

在 900 px 起，域名策略占左列，查询和内置名单在右列；维护为两列两行。窄屏按阅读顺序保持单列。Chromium 在 1280 px 和 390 px 验证卡片坐标、零横向溢出，以及四个域名字段和两个维护字段贴合卡片的内容宽度。

[桌面域名](evidence/desktop-columns/1280-domains.png) · [桌面维护](evidence/desktop-columns/1280-tools.png) · [移动域名](evidence/desktop-columns/390-domains.png) · [移动维护](evidence/desktop-columns/390-tools.png)

## 0.9.4-preview 轻量确认页

确认页借用 NekoEcho 评论卡片的奶油色、粉色边框、棕色按钮和圆角。桌面和移动端均使用内联样式和系统字体。Chromium 复测从邮件链接进入、主动确认、桌面手动重试和重复链接拒绝。确认页未发起文档之外的资源请求。

[桌面确认](evidence/confirmation-style/confirm-desktop.png) · [手机确认](evidence/confirmation-style/confirm-mobile.png) · [成功](evidence/confirmation-style/confirm-success.png) · [无效链接](evidence/confirmation-style/confirm-invalid.png) · [浏览器网络记录](evidence/confirmation-style/browser.json)

## 0.9.5-preview 确认页外观设置

猫耳参考本地 NekoLogin 登录卡片，用确认页的内联 CSS 构成。确认按钮在桌面和手机都右对齐。插件设置中的背景图 URL 支持站内路径及任意站点的 HTTP 或 HTTPS 图片地址。留空时没有图片请求。配置后由浏览器加载图片，不发送 Referer。

[桌面默认](evidence/confirmation-appearance/default/confirm-desktop.png) · [移动默认](evidence/confirmation-appearance/default/confirm-mobile.png) · [移动自定义背景](evidence/confirmation-appearance/image/confirm-mobile.png) · [实测](evidence/confirmation-appearance/http.txt)
