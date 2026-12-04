"""Focused 4-worker performance samples with observation installed only on fixture product copy."""
from concurrent.futures import ThreadPoolExecutor
import http.cookiejar
import json
import math
import re
from statistics import median
from subprocess import check_output
import time

from m3 import address, call, comment, db, desktop, origin, runtime

requests = runtime / "requests.jsonl"
admin = http.cookiejar.CookieJar()
_, page, _ = call("/admin/login.php", admin)
action = re.search(r'<form action="http://127\.0\.0\.1:18660([^"]+)"', page)[1]
assert call(action, admin, {"name": "fixtureadmin", "password": "fixture-admin-password"},
            headers={"Referer": origin + "/admin/login.php"})[0] == 302


def toggle(action):
    _, page, _ = call("/admin/plugins.php", admin)
    link = re.search(r'href="http://127\.0\.0\.1:18660([^"]*[?&]' + action + r'=NekoMailVerify[^"]*)"', page)[1]
    assert call(link, admin, headers={"Referer": origin + "/admin/plugins.php"})[0] == 302


def tail(start):
    with requests.open() as stream:
        stream.seek(start)
        return [json.loads(line) for line in stream if line.strip()]


def show(label, rows, ttfb=()):
    def metrics(values):
        ordered = sorted(values)
        return [round(median(ordered), 3), round(ordered[math.ceil(len(ordered) * .95) - 1], 3)]
    assert rows
    output = {"scenario": label, "n": len(rows), "workers": len({r["pid"] for r in rows}),
              "wallMsP50P95": metrics([r["wallMs"] for r in rows]),
              "cpuUsP50P95": metrics([r["cpuUs"] for r in rows]),
              "peakMaxBytes": max(r["peakBytes"] for r in rows),
              "coreReadsPerRequestMax": max(r["sqlReads"] for r in rows),
              "coreWritesPerRequestMax": max(r["sqlWrites"] for r in rows),
              "nmvReadsPerRequestMax": max(r["nmvQueries"].get("read", 0) if r["nmvQueries"] else 0 for r in rows),
              "nmvWritesPerRequestMax": max(r["nmvQueries"].get("write", 0) if r["nmvQueries"] else 0 for r in rows),
              "nmvSqlMsP50P95": metrics([r["nmvSqlMs"] for r in rows]),
              "nmvMailerLoads": sum(r["nmvMailer"] for r in rows),
              "nmvDomainIndexBytes": max(r["nmvPolicyBytes"] for r in rows)}
    if ttfb:
        output["ttfbMsP50P95"] = metrics(ttfb)
    print(json.dumps(output, ensure_ascii=False))
    return output


def load(path, n=24):
    tests = []
    for _ in range(n):
        value = check_output(["curl", "--noproxy", "*", "-fsS", "-o", "/dev/null",
                              "-w", "%{time_starttransfer}", origin + path], text=True)
        tests.append(float(value) * 1000)
    return tests


def sample_public(phase):
    for path in ("/", "/archives/3/"):
        load(path, 3)
        start = requests.stat().st_size
        tt = load(path)
        output = show(phase + " " + path, tail(start), tt)
        assert output["nmvReadsPerRequestMax"] == output["nmvWritesPerRequestMax"] == output["nmvMailerLoads"] == 0
        assert output["nmvDomainIndexBytes"] == 0


def sample_comment(label, address, jar):
    start = requests.stat().st_size
    started = time.monotonic()
    result = comment(address, jar)
    rows = [r for r in tail(start) if r["method"] == "POST"]
    detail = show(label, rows, [(time.monotonic() - started) * 1000])
    return result, detail


toggle("deactivate")
sample_public("off")
(result, stats) = sample_comment("off ordinary comment", "baselinefixture@example.test", http.cookiejar.CookieJar())
assert result[0] == 302
toggle("activate")
sample_public("on")
start = requests.stat().st_size
for _ in range(24):
    assert call("/archives/3/", desktop)[0] == 200
stage = show("on authorized fresh visits", tail(start))
assert stage["nmvReadsPerRequestMax"] == stage["nmvWritesPerRequestMax"] == stage["nmvDomainIndexBytes"] == 0
(result, stats) = sample_comment("on authorized comment", address, desktop)
assert result[0] == 302 and stats["nmvReadsPerRequestMax"] == 1 and stats["nmvWritesPerRequestMax"] == stats["nmvMailerLoads"] == 0

settings = json.loads(db.execute("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'").fetchone()[0])
with db:
    db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'",
               (json.dumps({**settings, "ipCount": 60, "siteCount": 60}),))
    db.execute("DELETE FROM typecho_nmv_send_events")
start = requests.stat().st_size
try:
    with ThreadPoolExecutor(max_workers=3) as executor:
        from secrets import token_hex
        slow = executor.submit(comment, "slow-" + token_hex(5) + "@example.test", http.cookiejar.CookieJar())
        normal = executor.submit(load, "/", 15)
        started = time.monotonic()
        slow_status, slow_body, _ = slow.result()
        slow_ms = (time.monotonic() - started) * 1000
        during = normal.result()
    assert slow_status == 403 and "还不确定邮件有没有发出去" in slow_body, (slow_status, slow_ms)
    rows = tail(start)
    show("slow unknown SMTP", [r for r in rows if r["method"] == "POST"], [slow_ms])
    show("guest while SMTP occupies worker", [r for r in rows if r["path"] == "/"], during)
    assert db.execute("SELECT count(*) FROM typecho_nmv_send_events").fetchone() == (1,)
    print(json.dumps({"databaseBytes": (runtime / "site/usr/fixture.db").stat().st_size,
                      "pageCount": db.execute("PRAGMA page_count").fetchone()[0],
                      "tables": {table: db.execute("SELECT count(*) FROM typecho_nmv_" + table).fetchone()[0]
                                 for table in ("emails", "browser_grants", "browsers", "challenges", "send_events", "logs")}}))
finally:
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name='plugin:NekoMailVerify'", (json.dumps(settings),))
