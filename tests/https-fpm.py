"""Real TLS between client and fixture Nginx and between PHP-FPM and the mail sink."""
from email import message_from_bytes, policy
import http.cookiejar
import json
from pathlib import Path
import re
import secrets
import sqlite3
import ssl
import sys
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import HTTPSHandler, HTTPCookieProcessor, HTTPRedirectHandler, ProxyHandler, Request, build_opener

runtime = Path(__file__).parent / ".runtime"
origin = "https://127.0.0.1:18665"
root = "/archives/1/"
route = "/neko-mail-verify-confirm"
cert = ssl.create_default_context(cafile=str(runtime / "tls-test.crt"))
db = sqlite3.connect(runtime / "site/usr/fixture.db")
smtp = db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0]
site = db.execute("SELECT value FROM typecho_options WHERE name='siteUrl'").fetchone()[0]
address = "tls-" + secrets.token_hex(5) + "@example.test"


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def call(path, jar=None, form=None, headers=None):
    opener = build_opener(ProxyHandler({}), HTTPSHandler(context=cert), HTTPCookieProcessor(jar), NoRedirect())
    try:
        response = opener.open(Request(origin + path, None if form is None else urlencode(form).encode(), headers or {}), timeout=18)
    except HTTPError as error:
        response = error
    with response:
        return response.code, response.read().decode(), response.headers


def send(jar):
    code, payload, _ = call(root + "comment?_neko_comment_guard=1", jar, headers={
        "X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "guard",
    })
    assert code == 200
    return call(root + "comment", jar, {
        "author": "Fixture TLS guest", "mail": address, "text": "TLS fixture comment",
        "neko_comment_guard": json.loads(payload)["token"],
    }, {"X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "submit", "Referer": origin + root})


starttls = "--starttls" in sys.argv
with db:
    db.execute("UPDATE typecho_options SET value=? WHERE name='siteUrl'", (origin,))
    db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (json.dumps({
        **json.loads(smtp), "smtpPort": 18670 if starttls else 18666, "smtpSecurity": "tls" if starttls else "ssl", "ipCount": 100, "siteCount": 100,
    }),))
try:
    pc, phone = http.cookiejar.CookieJar(), http.cookiejar.CookieJar()
    code, page, headers = send(pc)
    assert code == 403 and "验证邮件发出去啦" in page, (code, re.findall(r"NekoEcho:[^<]+", page))
    cookies = [c for c in headers.get_all("Set-Cookie", []) if "nmv_browser=" in c]
    assert len(cookies) == 1
    assert all(attr in cookies[0].lower() for attr in ("secure", "httponly", "samesite=lax", "path=/"))
    assert "domain=" not in cookies[0].lower()
    for file in runtime.glob("fixture-mail-*.eml"):
        message = message_from_bytes(file.read_bytes(), policy=policy.default)
        if str(message["To"]) == address:
            text = message.get_body(preferencelist=("plain",)).get_content()
            token = re.search(re.escape(origin + route) + r"#([a-f0-9]{64})", text)[1]
            break
    else:
        raise AssertionError("missing TLS mail")
    scheme = "STARTTLS" if starttls else "implicit TLS"
    print(f"Nginx HTTPS and PHP-FPM set Secure host-only cookie on original 403; independently verified {scheme} SMTP connection")
    code, page, headers = call(route, phone)
    csrf = re.search(r'name="_nmv" value="([a-f0-9]+)"', page)[1]
    assert code == 200 and headers["Referrer-Policy"] == "no-referrer"
    assert call(route, phone, {"token": token, "_nmv": csrf}, {"Origin": origin})[0] == 200
    assert send(pc)[0] == 302
    assert not any(c.name.endswith("nmv_browser") for c in phone)
    print("HTTPS end-to-end confirmation authorized original secure browser only")
    code, status, _ = call("/fixture-fpm-status")
    assert code == 200
    print("\n".join(row for row in status.splitlines() if row.startswith(("accepted conn", "listen queue", "idle processes", "active processes", "total processes", "max active processes", "max children reached"))))
finally:
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='siteUrl'", (site,))
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (smtp,))
