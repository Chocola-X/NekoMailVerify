"""Check browser cookie persistence and a different loopback source IP."""
import http.client
import json
from subprocess import run
from urllib.parse import urlencode
from m3 import address, db, desktop, origin, post, runtime

cookies = [{"name": c.name, "value": c.value, "expires": c.expires, "path": c.path,
            "secure": c.secure, "httpOnly": c.has_nonstandard_attr("HttpOnly"), "sameSite": "Lax"}
           for c in desktop if c.name.endswith(("nmv_browser", "nmv_renew"))]
result = run(["node", str(runtime.parent / "restart-browser.mjs")], input=json.dumps({
    "origin": origin, "cookies": cookies, "address": address,
}), text=True, check=True)
assert db.execute("SELECT count(*) FROM typecho_comments WHERE text='Fixture browser restarted' AND mail=?", (address,)).fetchone()[0] >= 1
h = http.client.HTTPConnection("127.0.0.1", 18660, source_address=("127.0.0.2", 0), timeout=5)
h.request("GET", post + "?_neko_comment_guard=1", headers={"X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "guard"})
response = h.getresponse()
assert response.status == 200
guard = json.loads(response.read())["token"]
h.close()
h = http.client.HTTPConnection("127.0.0.1", 18660, source_address=("127.0.0.2", 0), timeout=5)
h.request("POST", post, body=urlencode({"author": "Fixture alternate address", "mail": address,
                                       "text": "Fixture alternate source", "neko_comment_guard": guard}), headers={
    "Content-Type": "application/x-www-form-urlencoded", "User-Agent": "Fixture UA", "X-Requested-With": "XMLHttpRequest",
    "X-Neko-Comment": "submit", "Referer": origin + "/archives/1/",
    "Cookie": "; ".join(c["name"] + "=" + c["value"] for c in cookies),
})
attempt = h.getresponse()
assert attempt.status == 302, (attempt.status, attempt.read().decode().split("<div class=\"container\">")[-1][:150])
h.close()
assert db.execute("SELECT ip FROM typecho_comments WHERE text='Fixture alternate source' AND mail=? ORDER BY coid DESC", (address,)).fetchone()[0] == "127.0.0.2"
print("Credential remained usable after real change of connection source IP")
