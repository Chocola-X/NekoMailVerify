"""Exercise the domain editor through an authenticated isolated Typecho instance."""
import http.cookiejar
import json
import re
from m3 import call, comment, db, origin

admin = http.cookiejar.CookieJar()
_, page, _ = call("/admin/login.php", admin)
login = re.search(r'<form action="http://127\.0\.0\.1:18660([^"]+)"', page)[1]
assert call(login, admin, {"name": "fixtureadmin", "password": "fixture-admin-password"},
            headers={"Referer": origin + "/admin/login.php"})[0] == 302
panel = "/admin/extending.php?panel=NekoMailVerify%2Fpanel.php&tab=domains"
route = "/neko-mail-verify-admin"
_, page, _ = call(panel, admin)
token = re.search(r'name="_nmv" value="([a-f0-9]+)"', page)[1]
original = db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify' AND user=0").fetchone()[0]


def save(switch, blocked="blocked.example.test", allowed="", csrf=token, user=admin):
    return call(route, user, {"_nmv": csrf, "operation": "domain_policy", "confirm": "yes",
                              "useBuiltInDomains": switch, "blockedDomains": blocked, "allowedDomains": allowed})


def query(domain):
    code, page, _ = call(panel + "&q=" + domain, admin)
    assert code == 200
    return page


try:
    assert "禁止申请验证" in query("mailinator.com")
    assert save("0", user=None)[0] == 403
    assert save("0", csrf="wrong")[0] == 403
    assert save("0", blocked="https://example.test/")[0] == 400
    assert save("invalid")[0] == 400
    assert "禁止申请验证" in query("mailinator.com")

    status, _, headers = save("0", allowed="blocked.example.test")
    assert status == 302 and "tab=domains" in headers["Location"]
    assert "允许申请验证" in query("mailinator.com")
    page = query("child.blocked.example.test")
    assert "禁止申请验证" in page and 'value="0" selected' in page
    assert re.search(r'name="blockedDomains"[^>]*>blocked\.example\.test</textarea>', page)
    check = json.loads(db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0])
    assert check["smtpPort"] == json.loads(original)["smtpPort"]
    before = db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0]
    code, body, _ = comment("fixture@child.blocked.example.test", http.cookiejar.CookieJar())
    assert code == 403 and "邮箱的域名在这里用不了" in body
    assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0] == before
    print("Disabled built-in policy; saved custom blocklist still blocked subdomains without allocating a send")

    config = "/admin/options-plugin.php?config=NekoMailVerify"
    _, page, _ = call(config, admin)
    native_action = re.search(r'<form[^>]+action="http://127\.0\.0\.1:18660([^"]+)"', page)[1]
    from html import unescape
    native_action = unescape(native_action)
    fields = {key: value for key, value in check.items() if key not in ("useBuiltInDomains", "blockedDomains", "allowedDomains")}
    assert call(native_action, admin, fields, headers={"Referer": origin + config})[0] == 302
    assert "允许申请验证" in query("mailinator.com")
    assert "禁止申请验证" in query("child.blocked.example.test")
    print("Native plugin settings save preserved the domain editor's switch and lists")

    assert save("1", "", "mailinator.com")[0] == 302
    assert "允许申请验证" in query("sub.mailinator.com")
    assert save("1", "", "")[0] == 302
    assert "禁止申请验证" in query("mailinator.com")
    assert "允许申请验证" in query("child.blocked.example.test")
    print("Re-enabled built-in policy; custom exceptions and clearing the custom list took effect")
finally:
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify' AND user=0", (original,))
