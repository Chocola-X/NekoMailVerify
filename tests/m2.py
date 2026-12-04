"""Exercise the M2 admission hook and lifecycle through Typecho in the isolated fixture."""
import hashlib
import http.cookiejar
import json
from pathlib import Path
import re
import secrets
import sqlite3
import time
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import HTTPCookieProcessor, HTTPRedirectHandler, ProxyHandler, Request, build_opener

runtime = Path(__file__).parent / ".runtime"
base = "http://127.0.0.1:18660"
article = "/archives/1/"
comment = "/archives/1/comment"
mailbox = runtime / "smtp.log"
guest = "Fixture@example.test"
bearing = secrets.token_hex(32)
other_bearing = secrets.token_hex(32)
now = int(time.time())


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def request(path, form=None, headers=None, jar=None):
    opener = build_opener(ProxyHandler({}), NoRedirect(), HTTPCookieProcessor(jar))
    req = Request(base + path, None if form is None else urlencode(form).encode(), headers or {})
    try:
        response = opener.open(req, timeout=10)
    except HTTPError as error:
        response = error
    with response:
        return response.code, response.read().decode("utf-8", "replace")


def login(role):
    jar = http.cookiejar.CookieJar()
    status, page = request("/admin/login.php", jar=jar)
    assert status == 200
    path = re.search(r'<form action="http://127\.0\.0\.1:18660([^"]+)"', page)[1]
    status, _ = request(path, {"name": f"fixture{role}", "password": f"fixture-{role}-password"},
                        {"Referer": base + "/admin/login.php"}, jar)
    assert status == 302
    return jar


def switch_plugin(op):
    page = "/admin/plugins.php"
    status, body = request(page, jar=admin)
    assert status == 200
    link = re.search(r'href="http://127\.0\.0\.1:18660([^"]*[?&]' + op +
                     r'=NekoMailVerify[^"]*)"', body)[1]
    assert request(link, headers={"Referer": base + page}, jar=admin)[0] == 302
    print(f"Typecho {op}: HTTP 302")


def assert_post(label, expected, email=guest, cookie=None, account=None, text="Fixture M2 comment", marker=None):
    status, result = request(comment + "?_neko_comment_guard=1", headers={
        "X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "guard",
    })
    assert status == 200
    guard = json.loads(result)
    prefix = guard["cookie"].removesuffix("neko_comment_guard")
    headers = {
        "Referer": base + article, "X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "submit",
    }
    if cookie:
        headers["Cookie"] = prefix + "nmv_browser=" + cookie
    else:
        headers["Cookie"] = prefix + "__typecho_remember_mail=Fixture%40Example.test"
    if account:
        del headers["Cookie"]
    rows = db.execute("SELECT count(*) FROM typecho_comments").fetchone()[0]
    messages = mailbox.read_text().splitlines()
    status, result = request(comment, {
        "author": "Fixture M2 guest", "mail": email, "text": text, "parent": 1,
        "neko_comment_guard": guard["token"], "authorId": 1,
    }, headers, account)
    assert status == expected, (label, status, re.findall(r"NekoEcho:[^<]+", result))
    if marker:
        assert marker in result, label
    new_rows = db.execute("SELECT count(*) FROM typecho_comments").fetchone()[0]
    new_messages = mailbox.read_text().splitlines()
    gained = new_rows - rows
    mail_count = len(new_messages) - len(messages)
    assert gained == (1 if status == 302 else 0), label
    assert mail_count == gained, label
    print(f"{label}: HTTP {status}, comments +{gained}, notifications +{mail_count}")


def mutation(op, expected, email=guest, jar=None, valid_token=True, **fields):
    status, _ = request("/neko-mail-verify-admin", {
        "_nmv": token if valid_token else "bad", "operation": op, "email": email, **fields,
    }, jar=jar)
    assert status == expected, (op, status)
    print(f"admin {op}: HTTP {status}")


db = sqlite3.connect(runtime / "site/usr/fixture.db")
assert db.execute("SELECT value FROM typecho_nmv_meta WHERE name='schema'").fetchone() == (1,)
admin = login("admin")
member = login("member")
status, page = request("/admin/extending.php?panel=NekoMailVerify%2Fpanel.php", jar=admin)
assert status == 200
token = re.search(r'name="_nmv" value="([a-f0-9]+)"', page)[1]
hashes = [hashlib.sha256(c.encode()).hexdigest() for c in (bearing, other_bearing)]
with db:
    db.execute("UPDATE typecho_options SET value='0' WHERE name='commentsPostIntervalEnable'")
    db.execute("DELETE FROM typecho_nmv_challenges")
    db.execute("DELETE FROM typecho_nmv_browser_grants")
    db.execute("DELETE FROM typecho_nmv_browsers")
    db.execute("DELETE FROM typecho_nmv_emails")
    db.executemany("INSERT INTO typecho_nmv_emails(email) VALUES (?)", [(guest,), ("Other@example.test",)])
    first, second = [row[0] for row in db.execute("SELECT id FROM typecho_nmv_emails ORDER BY id")]
    db.executemany("INSERT INTO typecho_nmv_browsers VALUES (?, ?, ?)",
                   [(hash_, now, now + 3600) for hash_ in hashes])
    db.executemany("""INSERT INTO typecho_nmv_browser_grants(email_id,browser_hash,granted_at,renewed_at,expires_at)
                   VALUES (?, ?, ?, ?, ?)""",
                   [(first, hashes[0], now, now, now + 3600), (first, hashes[1], now, now, now + 3600)])
    db.executemany("""INSERT INTO typecho_nmv_challenges(token_hash,email_id,browser_hash,state,created_at,expires_at)
                   VALUES (?, ?, ?, 'sent', ?, ?)""",
                   [(secrets.token_hex(32), first, h, now, now + 3600) for h in hashes])

assert_post("history/remember cookie and forged authorId", 403, marker="需要先验证邮箱")
assert_post("random bearer", 403, cookie=secrets.token_hex(32), marker="需要先验证邮箱")
assert_post("authorized address, domain case normalized", 302, "Fixture@EXAMPLE.test", bearing)
assert_post("local part case preserved", 403, "fixture@example.test", bearing)
assert_post("same browser different email", 403, "Other@example.test", bearing)
assert_post("blocked disposable domain", 403, "Fixture@sub.mailinator.com", bearing, marker="邮箱的域名在这里用不了")
original_options = db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0]
try:
    for blocked, expected_message in [("", "需要先验证邮箱"), ("mailinator.com", "邮箱的域名在这里用不了")]:
        with db:
            db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'",
                       (json.dumps({"allowedDomains": "mailinator.com", "blockedDomains": blocked}),))
        assert_post("custom policy " + ("blocklist wins" if blocked else "allowlist still needs grant"),
                    403, "Fixture@sub.mailinator.com", bearing, marker=expected_message)
finally:
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (original_options,))
assert_post("normal account uses actual mailbox", 403, account=member)
assert_post("Typecho administrator exemption", 302, account=admin)
assert db.execute("SELECT mail FROM typecho_comments ORDER BY coid DESC LIMIT 1").fetchone() == ("owner@example.test",)
assert request("/neko-mail-verify-admin", jar=admin)[0] == 405
mutation("ban", 403, jar=member)
mutation("ban", 403, jar=admin, valid_token=False)
grant_id = db.execute("SELECT id FROM typecho_nmv_browser_grants WHERE email_id=? AND browser_hash=?",
                      (first, hashes[0])).fetchone()[0]
mutation("revoke", 302, jar=admin, grant=grant_id)
assert_post("revoked browser denied", 403, cookie=bearing)
assert_post("other browser still allowed", 302, cookie=other_bearing)
assert db.execute("SELECT state FROM typecho_nmv_challenges WHERE browser_hash=?", (hashes[0],)).fetchone() == ("cancelled",)
assert db.execute("SELECT state FROM typecho_nmv_challenges WHERE browser_hash=?", (hashes[1],)).fetchone() == ("sent",)
mutation("ban", 302, jar=admin)
assert_post("banned despite other browser grant", 403, cookie=other_bearing, marker="不能在这里留言")
mutation("unban", 302, jar=admin)
assert_post("unban does not revive grant", 403, cookie=other_bearing)
assert db.execute("SELECT count(*) FROM typecho_nmv_challenges WHERE state='cancelled'").fetchone() == (2,)
with db:
    db.execute("ALTER TABLE typecho_nmv_browsers RENAME TO fixture_missing_table")
try:
    assert_post("unavailable admission table fails closed", 403, cookie=bearing, marker="暂时无法核查评论权限")
finally:
    with db:
        db.execute("ALTER TABLE fixture_missing_table RENAME TO typecho_nmv_browsers")
switch_plugin("deactivate")
assert request("/neko-mail-verify-admin")[0] == 404
assert_post("core comment when plugin disabled", 302)
switch_plugin("activate")
assert db.execute("SELECT count(*) FROM typecho_nmv_challenges").fetchone() == (2,)
assert_post("activation preserves revoked authorization", 403, cookie=other_bearing)
print("M2 isolated HTTP and state assertions passed")
