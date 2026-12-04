"""Old filters enabled in isolation without any real Hunter key."""
import http.cookiejar
import json
import re
from m3 import address, call, comment, db, desktop, origin

admin = http.cookiejar.CookieJar()
_, page, _ = call("/admin/login.php", admin)
login = re.search(r'<form action="http://127\.0\.0\.1:18660([^"]+)"', page)[1]
assert call(login, admin, {"name": "fixtureadmin", "password": "fixture-admin-password"},
            headers={"Referer": origin + "/admin/login.php"})[0] == 302


def toggle(name, operation):
    state = json.loads(db.execute("SELECT value FROM typecho_options WHERE name='plugins'").fetchone()[0])
    if (name in state["activated"]) == (operation == "activate"):
        return
    path = "/admin/plugins.php"
    status, page, _ = call(path, admin)
    assert status == 200
    link = re.search(r'href="http://127\.0\.0\.1:18660([^"]*[?&]' + operation + '=' + name + r'[^"]*)"', page)[1]
    assert call(link, admin, headers={"Referer": origin + path})[0] == 302


old = db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0]
try:
    for name in ("CommentFilter", "EmailVerifyer"):
        toggle(name, "activate")
    keys = db.execute("SELECT value FROM typecho_options WHERE name='plugin:EmailVerifyer'").fetchone()[0]
    assert not any(str(key.get("key", "")).strip() for key in json.loads(json.loads(keys)["apiKeysJson"]))
    with db:
        db.execute("UPDATE typecho_options SET value=json_set(value,'$.ipCount',30,'$.siteCount',30) WHERE name='plugin:NekoMailVerify'")
    assert comment(address, desktop)[0] == 302
    assert db.execute("SELECT status FROM typecho_comments WHERE mail=? ORDER BY coid DESC LIMIT 1", (address,)).fetchone() == ("waiting",)
    status, body, _ = comment("parent@example.test", http.cookiejar.CookieJar())
    assert status == 403 and "验证邮件发出去啦" in body
    print("Both legacy filters enabled in isolated Typecho without Hunter network credentials; existing history cannot bypass browser proof")
    for name in ("EmailVerifyer", "CommentFilter"):
        toggle(name, "deactivate")
    assert comment(address, desktop)[0] == 302
    assert db.execute("SELECT status FROM typecho_comments WHERE mail=? ORDER BY coid DESC LIMIT 1", (address,)).fetchone() == ("waiting",)
    print("After turning both old filters off in the fixture, native moderation and current credential still worked")
finally:
    for name in ("EmailVerifyer", "CommentFilter"):
        toggle(name, "deactivate")
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (old,))
