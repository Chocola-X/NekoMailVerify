"""Measure isolated FPM OPcache and actual worker exhaustion with TLS SMTP."""
from concurrent.futures import ThreadPoolExecutor
import http.cookiejar
import json
import math
import re
import runpy
import secrets
from statistics import median
from subprocess import check_output
import time

bits = runpy.run_path(str(__import__("pathlib").Path(__file__).with_name("https-fpm.py")))
call, db, origin, runtime = (bits[key] for key in ("call", "db", "origin", "runtime"))
old_site = db.execute("SELECT value FROM typecho_options WHERE name='siteUrl'").fetchone()[0]
old_settings = db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0]
ca = str(runtime / "tls-test.crt")
single = ["curl", "--noproxy", "*", "--cacert", ca, "-fsS", "-o", "/dev/null",
          "-w", "%{time_starttransfer}", "--max-time", "25"]


def timing(path):
    return float(check_output(single + [origin + path], text=True)) * 1000


with db:
    db.execute("UPDATE typecho_options SET value=? WHERE name='siteUrl'", (origin,))
    db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'",
               (json.dumps({**json.loads(old_settings), "smtpPort": 18666, "smtpSecurity": "ssl", "siteCount": 100, "ipCount": 100}),))
try:
    admin = http.cookiejar.CookieJar()
    _, page, _ = call("/admin/login.php", admin)
    form = re.search(re.escape(origin) + r'([^"]*/action/login\?[^"]+)', page)[1]
    assert call(form, admin, {"name": "fixtureadmin", "password": "fixture-admin-password"},
                {"Referer": origin + "/admin/login.php"})[0] == 302

    def switch(op):
        _, page, _ = call("/admin/plugins.php", admin)
        link = re.search(r'href="' + re.escape(origin) + r'([^"]*[?&]' + op + r'=NekoMailVerify[^"]*)"', page)[1]
        assert call(link, admin, headers={"Referer": origin + "/admin/plugins.php"})[0] == 302

    for action in ["deactivate", "activate"]:
        switch(action)
        assert call("/fixture-opcache.php", form={"reset": "yes"})[0] == 200
        cold = round(timing("/"), 3)
        cached = json.loads(call("/fixture-opcache.php")[1])
        fast = sorted(timing("/") for _ in range(24))
        warm = json.loads(call("/fixture-opcache.php")[1])
        print(json.dumps({"phase": action, "coldHomeMs": cold, "warmHomeMsP50P95":
                         [round(median(fast), 3), round(fast[math.ceil(len(fast) * .95)-1], 3)],
                         "cacheAfterFirst": cached, "cacheAfterWarm": warm}))

    headers = {"X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "submit", "Referer": origin + "/archives/1/"}
    path = "/archives/1/comment"
    jobs = []
    for _ in range(4):
        jar = http.cookiejar.CookieJar()
        code, payload, _ = call(path + "?_neko_comment_guard=1", jar, headers={
            "X-Requested-With": "XMLHttpRequest", "X-Neko-Comment": "guard",
        })
        assert code == 200
        jobs.append((jar, {"author": "Fixture FPM", "mail": "slow-" + secrets.token_hex(4) + "@example.test",
                     "text": "fixture", "neko_comment_guard": json.loads(payload)["token"]}))
    with ThreadPoolExecutor(max_workers=5) as executor:
        futures = [executor.submit(call, path, jar, body, headers) for jar, body in jobs]
        for _ in range(20):
            code, state, _ = call("/fixture-fpm-status")
            assert code == 200
            if re.search(r"active processes:\s+4", state):
                break
            time.sleep(.2)
        else:
            raise AssertionError("FPM never reported four busy workers")
        started = time.monotonic()
        guest = executor.submit(timing, "/")
        results = [future.result() for future in futures]
        page_ttfb = guest.result()
        assert all(code == 403 and "结果暂未确认" in html for code, html, header in results)
        assert page_ttfb > 10000
        print(json.dumps({"slowRequests": len(results), "busyWorkersObserved": 4,
                          "guestTtfbMsWhileSaturated": round(page_ttfb, 3),
                          "sampleDurationMs": round((time.monotonic() - started) * 1000, 3)}))
finally:
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='siteUrl'", (old_site,))
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (old_settings,))
