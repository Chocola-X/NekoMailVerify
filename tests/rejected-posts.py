"""Check invalid submissions against the isolated fixture with the probe enabled."""
import hashlib
import hmac
import json
import secrets
import sqlite3
import time
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import Request, urlopen

runtime = Path(__file__).parent / ".runtime"
endpoint = "http://127.0.0.1:18660/archives/3/comment"
headers = {"X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "submit"}


def submit(form, extra=headers):
    request = Request(endpoint, urlencode(form).encode(), {
        "Referer": "http://127.0.0.1:18660/archives/3/",
        "Content-Type": "application/x-www-form-urlencoded",
        **extra,
    })
    try:
        with urlopen(request, timeout=4) as response:
            return response.status
    except HTTPError as error:
        return error.code


with urlopen(Request(endpoint + "?_neko_comment_guard=1", headers={
    "X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "guard",
}), timeout=4) as response:
    valid = json.load(response)["token"]
with sqlite3.connect(f"file:{runtime}/site/usr/fixture.db?mode=ro", uri=True) as db:
    secret = db.execute("SELECT value FROM typecho_options WHERE name='neko_comment_guard_secret'").fetchone()[0]
    rows_before = db.execute("SELECT count(*) FROM typecho_comments").fetchone()[0]
issued = int(time.time()) - 901
nonce = secrets.token_hex(16)
signature = hmac.new(secret.encode(), f"{issued}:{nonce}".encode(), hashlib.sha256).hexdigest()
expired = f"{issued}.{nonce}.{signature}"
base = {
    "author": "Fixture invalid guest", "mail": "invalid@example.test", "text": "Fixture rejection",
    "neko_comment_guard": valid,
}
cases = [
    ("ordinary-form", base, {}),
    ("missing-guard", {**base, "neko_comment_guard": ""}, headers),
    ("invalid-guard", {**base, "neko_comment_guard": "0." + nonce + "." + "0" * 64}, headers),
    ("expired-guard", {**base, "neko_comment_guard": expired}, headers),
    ("wrong-parent", {**base, "parent": 1}, headers),
    ("missing-text", {**base, "text": ""}, headers),
    ("invalid-mail", {**base, "mail": "fixture"}, headers),
    ("honeypot", {**base, "neko_comment_homepage": "fixture"}, headers),
]
before = (runtime / "gate.jsonl").read_bytes()
mail_before = (runtime / "smtp.log").read_bytes()
for label, form, extra in cases:
    status = submit(form, extra)
    assert status in (403, 500), (label, status)
    assert (runtime / "gate.jsonl").read_bytes() == before, label
    assert (runtime / "smtp.log").read_bytes() == mail_before, label
    print(f"{label} HTTP {status}, admission entries +0, SMTP +0")
with sqlite3.connect(f"file:{runtime}/site/usr/fixture.db?mode=ro", uri=True) as db:
    assert db.execute("SELECT count(*) FROM typecho_comments").fetchone()[0] == rows_before
print("Comment rows +0")
