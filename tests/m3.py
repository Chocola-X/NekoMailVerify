"""Isolated multi-worker HTTP, database and SMTP confirmation test."""
from concurrent.futures import ThreadPoolExecutor
import email
from email import policy
import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import sqlite3
import subprocess
from types import SimpleNamespace
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import HTTPCookieProcessor, HTTPRedirectHandler, ProxyHandler, Request, build_opener

runtime = Path(__file__).parent / ".runtime"
mariadb = os.environ.get("NMV_TEST_MARIADB") == "1"
origin = "http://127.0.0.1:18674" if mariadb else "http://127.0.0.1:18660"
post = "/archives/1/comment"
confirm = "/neko-mail-verify-confirm"


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def call(path, jar=None, form=None, method=None, headers=None):
    opener = build_opener(ProxyHandler({}), NoRedirect(), HTTPCookieProcessor(jar))
    request = Request(origin + path, None if form is None else urlencode(form).encode(), headers or {}, method=method)
    try:
        response = opener.open(request, timeout=20)
    except HTTPError as error:
        response = error
    with response:
        return response.code, response.read().decode("utf8"), response.headers


def comment(address, jar):
    code, body, _ = call(post + "?_neko_comment_guard=1", jar, headers={
        "X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "guard",
    })
    assert code == 200
    return call(post, jar, {"author": "Fixture M3 guest", "mail": address, "text": "Fixture M3 comment", "parent": 1,
                            "neko_comment_guard": json.loads(body)["token"]}, headers={
        "X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "submit", "Referer": origin + "/archives/1/",
    })


def plugin_action(admin, operation, required=True):
    code, page, _ = call("/admin/plugins.php", admin)
    assert code == 200
    link = re.search(r'href="' + re.escape(origin) + r'([^"]*[?&]' + operation + r'=NekoMailVerify[^"]*)"', page)
    if link:
        assert call(link[1], admin, headers={"Referer": origin + "/admin/plugins.php"})[0] == 302
    else:
        assert not required, f"Missing {operation} link"


def prepare():
    admin = http.cookiejar.CookieJar()
    code, page, _ = call("/admin/login.php", admin)
    assert code == 200
    action = re.search(r'<form action="' + re.escape(origin) + r'([^"]+)"', page)[1]
    assert call(action, admin, {"name": "fixtureadmin", "password": "fixture-admin-password"},
                headers={"Referer": origin + "/admin/login.php"})[0] == 302
    # Typecho sends a newly installed site's first administrator through this page.
    assert call("/admin/welcome.php", admin)[0] in (200, 302)
    plugin_action(admin, "activate", required=False)
    settings = {"smtpHost": "127.0.0.1", "smtpPort": 18663, "smtpUser": "fixture",
                "fromAddress": "sender@example.test", "emailCount": 1, "ipCount": 1}
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (json.dumps(settings),))
        db.execute("UPDATE typecho_options SET value='0' WHERE name='commentsPostIntervalEnable'")
        db.execute("DELETE FROM typecho_nmv_send_events")
    return admin


class MariaDbFixture:
    def __enter__(self):
        return self

    def __exit__(self, *_):
        pass

    @staticmethod
    def execute(sql, params=()):
        output = subprocess.check_output(
            ["php", "-d", "extension=pdo_mysql", "-d", "extension=mysqli",
             str(Path(__file__).with_name("mariadb-fixture.php")), "sql"],
            input=json.dumps([sql, params]), text=True,
        )
        # The fixture's own statements use autocommit; PHP workers get fresh connections.
        return SimpleNamespace(fetchone=lambda: tuple(json.loads(output)))


db = MariaDbFixture() if mariadb else sqlite3.connect(runtime / "site/usr/fixture.db")
if not mariadb:
    db.execute("PRAGMA foreign_keys=ON")
admin = prepare()
desktop, phone = http.cookiejar.CookieJar(), http.cookiejar.CookieJar()
address = "fixture-" + secrets.token_hex(5) + "@example.test"
mail_files = set(runtime.glob("fixture-mail-*.eml"))
start_rows = db.execute("SELECT count(*) FROM typecho_comments").fetchone()[0]
code, message, headers = comment(address, desktop)
assert code == 403 and "验证邮件发出去啦" in message, (code, re.findall(r"NekoEcho:[^<]+", message))
assert any(c.name.endswith("nmv_browser") and c.has_nonstandard_attr("HttpOnly") for c in desktop)
assert "no-store" in headers.get("Cache-Control", "")
assert len(set(runtime.glob("fixture-mail-*.eml")) - mail_files) == 1
mime = email.message_from_bytes((set(runtime.glob("fixture-mail-*.eml")) - mail_files).pop().read_bytes(), policy=policy.default)
body = mime.get_body(preferencelist=("plain",)).get_content()
assert "若非本人申请" in body
token = re.search(re.escape(origin) + r"/neko-mail-verify-confirm#([a-f0-9]{64})", body)[1]
html = mime.get_body(preferencelist=("html",)).get_content()
project_url = "https://github.com/Chocola-X/NekoMailVerify"
assert f'Powered By <a href="{project_url}"' in html
assert f'Powered By NekoMailVerify: {project_url}' in body
assert f'href="{origin}{confirm}#{token}"' in html
assert '打开邮箱确认页' in html and '若非本人申请' in html and '48 小时' in html
assert 'role="presentation"' in html and not re.search(r'<(?:img|script|link|iframe)\b', html, re.I)
assert 'linear-gradient' not in html and re.search(r'<body style="[^"]*background', html) is None
assert db.execute("SELECT count(*) FROM typecho_comments").fetchone()[0] == start_rows
assert db.execute("SELECT visitor_ip FROM typecho_nmv_logs WHERE category='send' AND subject=? ORDER BY id DESC LIMIT 1",
                  (address,)).fetchone() == ("127.0.0.1",)
print("SMTP captured one real multipart message with matching HTML/plain confirmation link; 403 stored host-only browser cookie")

with ThreadPoolExecutor(max_workers=4) as executor:
    duplicates = list(executor.map(lambda _: comment(address, desktop), range(4)))
assert all(code == 403 and "已经发过验证邮件" in body for code, body, _ in duplicates)
assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0] == 1
other_browser = http.cookiejar.CookieJar()
code, body, _ = comment(address, other_browser)
assert code == 403 and "此邮箱、当前网络" in body
print("Four concurrent duplicate applications reused pending challenge with one reservation")

assert call(confirm, phone, method="HEAD")[0] == 200
code, page, head = call(confirm, phone)
assert code == 200 and "no-store" in head["Cache-Control"] and head["Referrer-Policy"] == "no-referrer"
assert db.execute("SELECT count(*) FROM typecho_nmv_browser_grants g JOIN typecho_nmv_emails e ON g.email_id=e.id WHERE e.email=?",
                  (address,)).fetchone()[0] == 0
csrf = re.search(r'name="_nmv" value="([a-f0-9]+)"', page)[1]
assert call(confirm, phone, {"token": token, "_nmv": "bad"})[0] == 400
assert call(confirm, phone, {"token": token, "_nmv": csrf}, headers={"Origin": "https://example.test"})[0] == 400
assert call(confirm, phone, {"token": secrets.token_hex(32), "_nmv": csrf})[0] == 400
with ThreadPoolExecutor(max_workers=4) as executor:
    results = list(executor.map(lambda _: call(confirm, phone, {"token": token, "_nmv": csrf})[0], range(4)))
assert sorted(results) == [200, 400, 400, 400], results
assert not any(c.name.endswith("nmv_browser") for c in phone)
assert db.execute("SELECT visitor_ip FROM typecho_nmv_logs WHERE category='confirmed' AND subject=? ORDER BY id DESC LIMIT 1",
                  (address,)).fetchone() == ("127.0.0.1",)
assert comment(address, desktop)[0] == 302
print("GET/HEAD side-effect-free, origin/CSRF invalid rejected, concurrent token consumption exactly once, original browser only")
mail_files = set(runtime.glob("fixture-mail-*.eml"))
code, body, _ = comment(address, other_browser)
assert code == 403 and "验证邮件发出去啦" in body
assert db.execute("SELECT count(*) FROM typecho_comments").fetchone()[0] == start_rows + 1
code, body, _ = comment(address, http.cookiejar.CookieJar())
assert code == 403 and "此邮箱、当前网络" in body
code, body, _ = comment(f"other-{secrets.token_hex(3)}@example.test", http.cookiejar.CookieJar())
assert code == 403 and "当前网络" in body
new_messages = set(runtime.glob("fixture-mail-*.eml")) - mail_files
assert len(new_messages) == 1
new_body = email.message_from_bytes(new_messages.pop().read_bytes(), policy=policy.default).get_body(preferencelist=("plain",)).get_content()
second_token = re.search(re.escape(origin) + r"/neko-mail-verify-confirm#([a-f0-9]{64})", new_body)[1]
assert second_token != token
assert call(confirm, phone, {"token": second_token, "_nmv": csrf})[0] == 200
assert comment(address, other_browser)[0] == 302
assert db.execute("SELECT count(*) FROM typecho_nmv_send_events WHERE confirmed=1").fetchone()[0] == 2
print("Two independent browsers on the same IP verified the same mailbox; the second unconfirmed attempt blocked further sends")

with ThreadPoolExecutor(max_workers=4) as executor:
    results = list(executor.map(lambda i: comment(f"quota{i}-{secrets.token_hex(3)}@example.test",
                                                  http.cookiejar.CookieJar()), range(4)))
assert sum(code == 403 and "发送次数用完啦" in message for code, message, headers in results) == 3
assert sum(code == 403 and "验证邮件发出去啦" in message for code, message, headers in results) == 1
assert comment(address, phone)[0] == 403
assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0] == 3
assert db.execute("SELECT count(*) FROM typecho_comments").fetchone()[0] == start_rows + 2
assert db.execute("SELECT parent,status FROM typecho_comments WHERE mail=? ORDER BY coid DESC LIMIT 1",
                  (address,)).fetchone() == (1, "waiting")
print("Concurrent per-network limits enforced, manually resent comment entered moderation as a reply")

settings = json.loads(db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0])
with db:
    db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'",
               (json.dumps({**settings, "smtpPort": 18664, "ipCount": 10, "emailCount": 1}),))
try:
    failed = "failed-" + secrets.token_hex(4) + "@example.test"
    failure_jar = http.cookiejar.CookieJar()
    status, message, _ = comment(failed, failure_jar)
    assert status == 403 and "验证邮件没发出去" in message
    status, message, _ = comment(failed, failure_jar)
    assert status == 403 and "发送次数用完啦" in message
    assert db.execute("SELECT count(*) FROM typecho_nmv_send_events WHERE email=?", (failed,)).fetchone() == (1,)
    assert db.execute("SELECT visitor_ip FROM typecho_nmv_logs WHERE category='smtp' AND subject=? ORDER BY id DESC LIMIT 1",
                      (failed,)).fetchone() == ("127.0.0.1",)
    assert comment(address, desktop)[0] == 302
    print("Unreachable SMTP fails closed, reservation retained, authorized comments still work")
finally:
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (json.dumps(settings),))

before_reactivation = db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0]
plugin_action(admin, "deactivate")
plugin_action(admin, "activate")
restored = json.loads(db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0])
assert all(restored[key] == value for key, value in settings.items())
assert comment(address, desktop)[0] == 302
assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0] == before_reactivation
print("Reactivation kept settings and authorized the original browser without reserving another email")
