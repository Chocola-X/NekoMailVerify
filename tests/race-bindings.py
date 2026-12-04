"""Real HTTP checks for multi-email isolation and confirmation vs moderation."""
from concurrent.futures import ThreadPoolExecutor
from email import message_from_bytes, policy
import http.cookiejar
import json
import re
import secrets
from m3 import address, call, comment, confirm, db, desktop, origin, runtime

with db:
    settings = db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0]
    db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'",
               (json.dumps({**json.loads(settings), "ipCount": 30, "siteCount": 30}),))
admin = http.cookiejar.CookieJar()
_, page, _ = call("/admin/login.php", admin)
link = re.search(r'<form action="http://127\.0\.0\.1:18660([^"]+)"', page)[1]
assert call(link, admin, {"name": "fixtureadmin", "password": "fixture-admin-password"},
            headers={"Referer": origin + "/admin/login.php"})[0] == 302
_, page, _ = call("/admin/extending.php?panel=NekoMailVerify%2Fpanel.php&tab=tools", admin)
admin_csrf = re.search(r'name="_nmv" value="([a-f0-9]+)"', page)[1]


def operation(op, address):
    return call("/neko-mail-verify-admin", admin, {"operation": op, "email": address,
                "confirm": "yes", "_nmv": admin_csrf})[0]


def pending(tag):
    mailbox = "multi-" + tag + "-" + secrets.token_hex(4) + "@example.test"
    snapshot = set(runtime.glob("fixture-mail-*.eml"))
    status, body, _ = comment(mailbox, desktop)
    assert status == 403 and "验证邮件发出去啦" in body
    for path in set(runtime.glob("fixture-mail-*.eml")) - snapshot:
        msg = message_from_bytes(path.read_bytes(), policy=policy.default)
        if str(msg["To"]) == mailbox:
            text = msg.get_body(preferencelist=("plain",)).get_content()
            secret = re.search(r"neko-mail-verify-confirm#([a-f0-9]{64})", text)[1]
            break
    else:
        raise AssertionError("The SMTP fixture did not capture the expected recipient")
    phone = http.cookiejar.CookieJar()
    _, html, _ = call(confirm, phone)
    csrf = re.search(r'name="_nmv" value="([a-f0-9]+)"', html)[1]
    return mailbox, lambda: call(confirm, phone, {"token": secret, "_nmv": csrf})[0]


try:
    second, accept_second = pending("second")
    assert accept_second() == 200
    assert comment(address, desktop)[0] == 302
    assert comment(second, desktop)[0] == 302
    assert operation("revoke_all", address) == 302
    assert comment(address, desktop)[0] == 403
    assert comment(second, desktop)[0] == 302
    print("Two real emails authorized on the same browser; revoking one left the other intact")
    target, accept_target = pending("race")
    with ThreadPoolExecutor(max_workers=2) as executor:
        confirmation = executor.submit(accept_target)
        ban = executor.submit(operation, "ban", target)
        assert confirmation.result() in (200, 400) and ban.result() == 302
    assert comment(target, desktop)[0] == 403
    assert operation("unban", target) == 302
    assert comment(target, desktop)[0] == 403
    assert accept_target() == 400
    assert db.execute("""SELECT count(*) FROM typecho_nmv_browser_grants g JOIN typecho_nmv_emails e ON e.id=g.email_id
                      WHERE e.email=? AND g.revoked_at IS NULL""", (target,)).fetchone() == (0,)
    print("Admin ban vs concurrent confirmation never left a live binding and unban cannot revive old token")
    policy_mail, accept_policy = pending("domain-policy")
    before = db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0]
    with db:
        db.execute("UPDATE typecho_options SET value=json_set(value,'$.blockedDomains','example.test') WHERE name='plugin:NekoMailVerify'")
    assert accept_policy() == 400
    assert comment(second, desktop)[0] == 403
    assert comment("new@example.test", desktop)[0] == 403
    assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0] == before
    with db:
        db.execute("UPDATE typecho_options SET value=json_set(value,'$.blockedDomains','') WHERE name='plugin:NekoMailVerify'")
    assert accept_policy() == 200
    assert comment(policy_mail, desktop)[0] == 302
    assert comment(second, desktop)[0] == 302
    print("Updated custom policy applies to request, confirmation and commenting; lifting policy preserves eligible state")
finally:
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (settings,))
