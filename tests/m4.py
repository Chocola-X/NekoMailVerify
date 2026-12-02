"""Exercise M3 plus staged visits for browser renewal with the same cookie jar."""
from concurrent.futures import ThreadPoolExecutor
import hashlib
import time
from m3 import call, comment, db, address, desktop, origin

browser = next(c for c in desktop if c.name.endswith("nmv_browser"))
hint = next(c for c in desktop if c.name.endswith("nmv_renew"))
now = int(time.time())
assert browser.expires > now + 3600 * 24 * 3600
assert hint.value.split(".")[1] == "1"
code, _, headers = call("/", desktop)
assert code == 200 and not any("nmv_" in cookie for cookie in headers.get_all("Set-Cookie", []))
print("Successful comment upgraded pending credential; signed fresh hint caused no renewal cookie write")

browser_hash = hashlib.sha256(browser.value.encode()).hexdigest()
with db:
    db.execute("""UPDATE typecho_nmv_browser_grants SET renewed_at=?, expires_at=?
               WHERE browser_hash=?""", (now - 8 * 86400, now + 20 * 86400, browser_hash))
desktop.clear(hint.domain, hint.path, hint.name)
with ThreadPoolExecutor(max_workers=4) as executor:
    results = list(executor.map(lambda _: call("/archives/3/", desktop), range(4)))
assert all(code == 200 for code, _, _ in results)
assert any("no-store" in headers.get("Cache-Control", "") for _, _, headers in results)
renewed, expires = db.execute("""SELECT renewed_at,expires_at FROM typecho_nmv_browser_grants WHERE browser_hash=?""",
                             (browser_hash,)).fetchone()
assert renewed >= now and expires >= now + 3650 * 86400
print("Four parallel regular visits slid active expiry to now plus 3650 days")

with db:
    db.execute("UPDATE typecho_nmv_browser_grants SET revoked_at=? WHERE browser_hash=?", (now, browser_hash))
desktop.clear(hint.domain, hint.path, hint.name)
code, _, headers = call("/archives/3/", desktop)
assert code == 200
assert not any("nmv_browser" in cookie for cookie in headers.get_all("Set-Cookie", []))
assert db.execute("SELECT revoked_at,expires_at FROM typecho_nmv_browser_grants WHERE browser_hash=?",
                  (browser_hash,)).fetchone() == (now, expires)
assert comment(address, desktop)[0] == 403
print("Revoked binding did not renew or pass admission")
