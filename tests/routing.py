"""Subdirectory, no-rewrite and untrusted forwarding/Host checks."""
import http.cookiejar
import json
import re
import secrets
from m3 import call, db, origin

old_site = db.execute("SELECT value FROM typecho_options WHERE name='siteUrl'").fetchone()[0]
old_rewrite = db.execute("SELECT value FROM typecho_options WHERE name='rewrite'").fetchone()[0]
settings = db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0]
root = "/nmv-sub/index.php/archives/1/"
confirm = "/nmv-sub/index.php/neko-mail-verify-confirm"
with db:
    db.execute("UPDATE typecho_options SET value=? WHERE name='siteUrl'", (origin + "/nmv-sub/",))
    db.execute("UPDATE typecho_options SET value='0' WHERE name='rewrite'")
    db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'",
               (json.dumps({**json.loads(settings), "ipCount":100, "siteCount": 100}),))
try:
    status, body, _ = call(root + "comment?_neko_comment_guard=1", headers={
        "X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "guard",
    })
    assert status == 200, status
    form = {"author": "Fixture routing guest", "mail": "route-" + secrets.token_hex(4) + "@example.test",
            "text": "Fixture subdirectory", "neko_comment_guard": json.loads(body)["token"]}
    headers = {"X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "submit", "Referer": origin + root}
    original_reservations = db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0]
    status, body, _ = call(root + "comment", form=form, headers={**headers, "Host": "attacker.example.test"})
    assert status == 403
    assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0] == original_reservations
    jar = http.cookiejar.CookieJar()
    status, body, _ = call(root + "comment", jar, form, headers={**headers, "X-Forwarded-For": "192.0.2.1"})
    assert status == 403 and "验证邮件发出去啦" in body, (status, re.findall(r"NekoEcho:[^<]+", body))
    cookie = next(cookie for cookie in jar if cookie.name.endswith("nmv_browser"))
    assert cookie.path == "/nmv-sub/"
    assert db.execute("SELECT network FROM typecho_nmv_send_events WHERE email=?", (form["mail"],)).fetchone() == ("7f000001",)
    status, body, _ = call(confirm, jar)
    assert status == 200 and "确认评论邮箱" in body
    print("Subdirectory + no rewrite routes and cookie path verified; foreign Host rejected and forwarded IP ignored")
finally:
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='siteUrl'", (old_site,))
        db.execute("UPDATE typecho_options SET value=? WHERE name='rewrite'", (old_rewrite,))
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (settings,))
