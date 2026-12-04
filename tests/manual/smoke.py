"""One-time integration check for an empty manual fixture. Restores the test DB."""
from http.cookiejar import CookieJar
import json
from pathlib import Path
import re
import sqlite3
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import HTTPCookieProcessor, HTTPRedirectHandler, ProxyHandler, Request, build_opener

work = Path(__file__).resolve().parent.parent / ".runtime" / "manual"
site = "http://127.0.0.1:18670"
inbox = "http://127.0.0.2:18671"
article = "/archives/1/"
post = article + "comment"
recipient = "smoke@example.test"


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def request(url, jar=None, form=None, headers=None, method=None):
    opener = build_opener(ProxyHandler({}), HTTPCookieProcessor(jar), NoRedirect())
    req = Request(url, None if form is None else urlencode(form).encode(), headers or {}, method=method)
    try:
        response = opener.open(req, timeout=12)
    except HTTPError as error:
        response = error
    with response:
        return response.code, response.read().decode("utf-8"), response.headers


def comment(jar):
    status, content, _ = request(site + post + "?_neko_comment_guard=1", jar, headers={
        "X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "guard",
    })
    assert status == 200
    return request(site + post, jar, {
        "author": "本地冒烟测试", "mail": recipient, "text": "这是一条用于验证测试环境的评论。", "parent": 1,
        "neko_comment_guard": json.loads(content)["token"],
    }, headers={
        "Referer": site + article, "X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "submit",
        "User-Agent": "NekoMailVerify local fixture",
    })


assert json.loads(request(inbox + "/api/v1/messages")[1])["total"] == 0
with sqlite3.connect(work / "site/usr/manual.db") as db, sqlite3.connect(":memory:") as backup:
    assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone()[0] == 0
    db.backup(backup)
    try:
        desktop, confirmation = CookieJar(), CookieJar()
        code, body, _ = comment(desktop)
        assert code == 403 and "验证邮件发出去啦" in body, (code, re.findall(r"NekoEcho:[^<]+", body))
        assert db.execute("SELECT count(*) FROM typecho_comments").fetchone() == (1,)
        messages = json.loads(request(inbox + "/api/v1/messages")[1])["messages"]
        assert len(messages) == 1 and messages[0]["To"][0]["Address"] == recipient
        email = json.loads(request(inbox + "/api/v1/message/" + messages[0]["ID"])[1])
        secret = re.search(r"neko-mail-verify-confirm#([a-f0-9]{64})", email["Text"])[1]
        url = site + "/neko-mail-verify-confirm"
        status, body, _ = request(url, confirmation)
        csrf = re.search(r'name="_nmv" value="([a-f0-9]+)"', body)[1]
        assert status == 200 and "若非本人申请" in body
        assert request(url, confirmation, {"_nmv": csrf, "token": secret}, {"Origin": site})[0] == 200
        assert all(not item.name.endswith("nmv_browser") for item in confirmation)
        assert comment(desktop)[0] == 302
        assert db.execute("SELECT status,parent FROM typecho_comments WHERE mail=?", (recipient,)).fetchone() == ("waiting", 1)
        messages = json.loads(request(inbox + "/api/v1/messages")[1])["messages"]
        assert any(msg["To"][0]["Address"] == "owner@example.test" for msg in messages)
        print("Mailpit 收到验证邮件和待审核通知，另一个会话确认后仅原会话可重试，原评论进入待审核。")
    finally:
        backup.backup(db)
        latest = json.loads(request(inbox + "/api/v1/messages")[1])["messages"]
        if latest and all(msg["To"][0]["Address"] in {recipient, "owner@example.test"} for msg in latest):
            assert request(inbox + "/api/v1/messages", method="DELETE")[0] in (200, 204)
assert json.loads(request(inbox + "/api/v1/messages")[1])["total"] == 0
print("已恢复测试站初始状态，Mailpit 收件箱为空。")
