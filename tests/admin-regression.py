"""Typecho pages, paging, protected actions, and before/after notifier class loading."""
from concurrent.futures import ThreadPoolExecutor
import http.cookiejar
import json
import re
import secrets
import time
from m3 import address, call, comment, db, desktop, origin, runtime

admin = http.cookiejar.CookieJar()
_, page, _ = call("/admin/login.php", admin)
link = re.search(r'<form action="http://127\.0\.0\.1:18660([^"]+)"', page)[1]
assert call(link, admin, {"name": "fixtureadmin", "password": "fixture-admin-password"},
            headers={"Referer": origin + "/admin/login.php"})[0] == 302
panel = "/admin/extending.php?panel=NekoMailVerify%2Fpanel.php"
_, page, _ = call(panel + "&tab=tools", admin)
csrf = re.search(r'name="_nmv" value="([a-f0-9]+)"', page)[1]
fixture_id = "paging-" + secrets.token_hex(4)
with db:
    db.executemany("INSERT INTO typecho_nmv_emails(email, registered,banned) VALUES (?,1,?)",
                   [(f"{fixture_id}-{i:02}@example.test", i < 16) for i in range(67)])
for n, current, count in [(1, 1, 50), (2, 2, 17), (9999, 2, 17)]:
    code, page, _ = call(panel + f"&tab=emails&q={fixture_id}&page={n}", admin)
    assert code == 200
    assert len(re.findall(r'<td[^>]*data-label="邮箱"[^>]*><span>' + fixture_id + r'-[0-9]+@example\.test</span></td>', page)) == count
    assert f"第 {current} / 2 页，共 67 条" in page
code, page, _ = call(panel + f"&tab=emails&q={fixture_id}&state=banned", admin)
assert code == 200 and len(re.findall(r'<td[^>]*data-label="邮箱"[^>]*><span>' + fixture_id + r'-[0-9]+@example\.test</span></td>', page)) == 16
assert "没有符合条件" in call(panel + "&tab=emails&q=%27%20OR%201%3D1%20--", admin)[1]
print("Dashboard pagination 50/17, out-of-range jump clamped, 16 filtered bans; search escaping verified")

for value in ["evil@example.test\r\nBcc:x@example.test", "guest@example.test\0", "not an email"]:
    code, _, _ = call("/neko-mail-verify-admin", admin, {"operation": "ban", "_nmv": csrf, "email": value})
    assert code == 400
code, _, headers = call("/neko-mail-verify-admin", admin, {
    "operation": "note", "_nmv": csrf,
    "email": f"{fixture_id}-00@example.test", "note": "fixture", "redirect": "https://external.example.test/",
})
assert code == 302 and headers["Location"].startswith(origin + "/admin/extending.php")
print("Admin CRLF/NUL parameters rejected; request redirect parameter ignored")

registry = db.execute("SELECT value FROM typecho_options WHERE name='plugins'").fetchone()[0]
settings = db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0]
counter = runtime / "smtp.log"
try:
    with db:
        db.execute("UPDATE typecho_options SET value=json_set(value,'$.ipCount',100) WHERE name='plugin:NekoMailVerify'")
    for first in ("CommentNotifier", "NekoMailVerify"):
        handles = json.loads(registry)
        notifier = "TypechoPlugin\\CommentNotifier\\Plugin::render"
        nmv = "TypechoPlugin\\NekoMailVerify\\Plugin::renewOnVisit"
        handles["handles"]["index.php:begin"] = [notifier, nmv] if first == "CommentNotifier" else [nmv, notifier]
        with db:
            db.execute("UPDATE typecho_options SET value=? WHERE name='plugins'", (json.dumps(handles),))
        mail_before = counter.read_text().splitlines()
        status, body, _ = comment(f"loader-{secrets.token_hex(5)}@example.test", http.cookiejar.CookieJar())
        assert status == 403 and "验证邮件发出去啦" in body
        assert len(counter.read_text().splitlines()) == len(mail_before) + 1
        assert comment(address, desktop)[0] == 302
        assert len(counter.read_text().splitlines()) == len(mail_before) + 2
        print(f"{first} loaded first: rejection sent only verification, authorized comment sent native notification")
    with db:
        db.execute("UPDATE typecho_options SET value=json_set(value,'$.siteCount',1) WHERE name='plugin:NekoMailVerify'")
    before = db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0]
    now = int(time.time())
    with ThreadPoolExecutor(max_workers=8) as executor:
        replies = list(executor.map(lambda i: comment(f"flood-{i}-{fixture_id}@example.test", http.cookiejar.CookieJar())[0], range(100)))
    assert replies == [403] * 100
    assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0] == before
    assert db.execute("SELECT count(*) FROM typecho_nmv_logs WHERE category='blocked' AND created_at>=?", (now,)).fetchone()[0] <= 1
    print("100 concurrent blocked attempts preserved quota and created at most one interruption sample")
finally:
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugins'", (registry,))
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (settings,))
