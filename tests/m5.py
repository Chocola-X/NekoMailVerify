"""Dashboard, audit, bounded retention and fixed-source update in the fixture."""
import fcntl
import hashlib
import http.cookiejar
import json
import re
import time
from email import message_from_bytes, policy
from m3 import call, comment, db, origin, runtime, address

admin = http.cookiejar.CookieJar()
status, page, _ = call("/admin/login.php", admin)
link = re.search(r'<form action="http://127\.0\.0\.1:18660([^"]+)"', page)[1]
assert call(link, admin, {"name": "fixtureadmin", "password": "fixture-admin-password"},
            headers={"Referer": origin + "/admin/login.php"})[0] == 302
panel = "/admin/extending.php?panel=NekoMailVerify%2Fpanel.php"
status, page, _ = call(panel, admin)
assert status == 200 and "曾验证邮箱" in page
assert "全站额度已用 / 剩余" in page
for tab in ["emails", "grants", "domains", "logs", "tools"]:
    assert call(panel + f"&tab={tab}", admin)[0] == 200
token = re.search(r'name="_nmv" value="([a-f0-9]+)"', call(panel + "&tab=tools", admin)[1])[1]


def action(operation, expected=302, **fields):
    status, page, _ = call("/neko-mail-verify-admin", admin, {"operation": operation, "_nmv": token,
                                                           "confirm": "yes", **fields})
    assert status == expected, (operation, status)
    return page


assert call("/neko-mail-verify-admin", form={"operation": "cleanup", "_nmv": token, "confirm": "yes"})[0] == 403
action("cleanup", 400, confirm="no")
action("note", email="registered@example.test", note="<b>fixture</b>")
registered = call(panel + "&tab=emails&q=registered", admin)[1]
assert "&lt;b&gt;fixture&lt;/b&gt;" in registered
assert "<b>fixture</b>" not in registered
action("ban", email="registered@example.test")
assert "封禁" in call(panel + "&tab=emails&state=banned&q=registered", admin)[1]
action("smtp_password", smtpPassword="fixture-non-secret-value")
assert "fixture-non-secret-value" not in call(panel + "&tab=tools", admin)[1]
events_before = db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()
mail_before = set(runtime.glob("fixture-mail-*.eml"))
audit_before = db.execute("SELECT count(*) FROM typecho_nmv_logs WHERE category='admin' AND event='smtp_test_sent'").fetchone()[0]
assert call("/neko-mail-verify-admin", form={"operation": "smtp_test", "_nmv": token, "confirm": "yes"})[0] == 403
action("smtp_test", 403, _nmv="invalid")
action("smtp_test", 400, confirm="no")
assert set(runtime.glob("fixture-mail-*.eml")) == mail_before
action("smtp_test", email="ignored@example.test")
action("smtp_test")
test_messages = set(runtime.glob("fixture-mail-*.eml")) - mail_before
assert len(test_messages) == 2
for path in test_messages:
    message = message_from_bytes(path.read_bytes(), policy=policy.default)
    assert message["To"].addresses[0].addr_spec == "owner@example.test"
    assert "SMTP 测试" in str(message["Subject"])
    assert "/neko-mail-verify-confirm" not in message.get_body(preferencelist=("plain",)).get_content()
assert db.execute("SELECT count(*) FROM typecho_nmv_logs WHERE category='admin' AND event='smtp_test_sent'").fetchone()[0] == audit_before + 2
assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone() == events_before
action("reset_email", email=address)
action("reset_network", address="127.0.0.1")
assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone() == events_before
assert db.execute("SELECT count(*) FROM typecho_nmv_logs WHERE category='admin' AND event LIKE 'reset_%'").fetchone() == (2,)
print("Two immediate admin tests reached the account mailbox without spending comment quota; unauthorized requests sent nothing")

now = int(time.time())
saved = json.loads(db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0])
with db:
    db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'",
               (json.dumps({**saved, "logCount_admin": 3, "logDays_smtp": 1, "siteCount": 1}),))
    db.execute("INSERT INTO typecho_nmv_logs(category,event,created_at,subject) VALUES('smtp','fixture_old',?,'')", (now - 172800,))
for _ in range(8):
    action("note", email="registered@example.test", note="fixture")
action("cleanup")
assert db.execute("SELECT count(*) FROM typecho_nmv_logs WHERE category='admin'").fetchone() == (3,)
assert db.execute("SELECT count(*) FROM typecho_nmv_logs WHERE event='fixture_old'").fetchone() == (0,)
assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone() == events_before
for _ in range(12):
    status, message, _ = comment("blocked-flood@example.test", http.cookiejar.CookieJar())
    assert status == 403 and "已达上限" in message
assert db.execute("SELECT count(*) FROM typecho_nmv_logs WHERE category='blocked' AND created_at>?", (now,)).fetchone()[0] <= 1
print("Independent age/count retention, security quotas preserved and sampled flood bounded")
fixture_data = runtime / "site/usr/plugins/NekoMailVerify/data"
baseline_hash = hashlib.sha256((fixture_data / "disposable-bundled.php").read_bytes()).digest()
with (fixture_data / "disposable-update.lock").open("w") as lock:
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    action("domain_update", 503)
assert hashlib.sha256((fixture_data / "disposable-bundled.php").read_bytes()).digest() == baseline_hash
print("Concurrent domain update refused; offline snapshot untouched")
with db:
    db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (json.dumps(saved),))
