"""Compare actual socket and resolver calls through the fixture observer."""
import http.cookiejar
import json
import secrets
from m3 import address, call, comment, db, desktop, runtime

socket_log = runtime / "sockets.log"
settings = db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0]
registry = db.execute("SELECT value FROM typecho_options WHERE name='plugins'").fetchone()[0]


def delta(start):
    with socket_log.open() as stream:
        stream.seek(start)
        return [line.strip() for line in stream if line.strip()]


try:
    with db:
        config = json.loads(registry)
        config["handles"].pop("Widget_Feedback:finishComment", None)
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugins'", (json.dumps(config),))
        db.execute("UPDATE typecho_options SET value=json_set(value,'$.ipCount',30) WHERE name='plugin:NekoMailVerify'")
    start = socket_log.stat().st_size
    assert call("/")[0] == 200
    assert call("/archives/3/", desktop)[0] == 200
    assert comment(address, desktop)[0] == 302
    assert delta(start) == []
    print("Guest homepage, authorized fresh access and allowed comment with notifier isolated: 0 IP connect/getaddrinfo calls")
    start = socket_log.stat().st_size
    status, body, _ = comment("socket-" + secrets.token_hex(4) + "@example.test", http.cookiejar.CookieJar())
    assert status == 403 and "验证邮件发出去啦" in body
    assert "connect 18663" in delta(start)
    print("Positive control: first request opened SMTP socket only after reservation")
finally:
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugins'", (registry,))
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (settings,))
