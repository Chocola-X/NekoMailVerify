"""Check the optional confirmation background through the actual Typecho settings form."""
from html import unescape
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import http.cookiejar
import json
import os
from pathlib import Path
import re
import shutil
from subprocess import run
from threading import Thread
from m3 import call, confirm, db, origin, runtime

admin = http.cookiejar.CookieJar()
_, login_page, _ = call("/admin/login.php", admin)
login = re.search(r'<form action="http://127\.0\.0\.1:18660([^"]+)"', login_page)[1]
assert call(login, admin, {"name": "fixtureadmin", "password": "fixture-admin-password"},
            headers={"Referer": origin + "/admin/login.php"})[0] == 302
config = "/admin/options-plugin.php?config=NekoMailVerify"
status, form, _ = call(config, admin)
assert status == 200 and 'name="confirmationBackgroundUrl"' in form
target = unescape(re.search(r'<form[^>]+action="http://127\.0\.0\.1:18660([^"]+)"', form)[1])
option = "plugin:NekoMailVerify"


def values():
    return json.loads(db.execute("SELECT value FROM typecho_options WHERE name=?", (option,)).fetchone()[0])


original = values()


def save(url):
    data = {key: val for key, val in values().items()
            if val is not None and key not in ("blockedDomains", "allowedDomains", "useBuiltInDomains")}
    return call(target, admin, {**data, "confirmationBackgroundUrl": url},
                headers={"Referer": origin + config})


def browser(label, path=None):
    destination = runtime / f"confirmation-{label}"
    destination.mkdir(exist_ok=True)
    environment = os.environ.copy()
    if path:
        environment["NMV_CONFIRM_BACKGROUND_PATH"] = path
    with (destination / "network.json").open("w") as output:
        run(["node", str(Path(__file__).with_name("m4-browser.mjs")), "--style-review"], env=environment,
            check=True, stdout=output)
    for file in ("confirm-desktop.png", "m4-confirm.png", "confirm-success.png", "confirm-invalid.png"):
        shutil.copyfile(runtime / file, destination / ("confirm-mobile.png" if file == "m4-confirm.png" else file))


try:
    for invalid in ("//images.example.test/bg.png", "file:///tmp/background.png",
                    "javascript:alert(1)", "https://images.example.test/bg'bad.png", "https://user:password@images.example.test/a.png"):
        before = values()
        assert save(invalid)[0] == 302
        assert values() == before, invalid
    absolute = origin + "/usr/themes/NekoEcho/assets/images/articles_background.webp?width=1000"
    assert save(absolute)[0] == 302
    assert values()["confirmationBackgroundUrl"] == absolute
    status, html, headers = call(confirm)
    assert status == 200 and absolute in html and "img-src 'self' http: https: data:;" in headers["Content-Security-Policy"]
    assert headers["Referrer-Policy"] == "no-referrer"
    assert save("https://images.example.test/bg.png")[0] == 302
    assert values()["confirmationBackgroundUrl"] == "https://images.example.test/bg.png"
    print("The settings form accepts same-site paths and external HTTPS URLs, and rejects unsupported schemes")
    with db:
        db.execute("UPDATE typecho_options SET value=json_set(value,'$.ipCount',30) WHERE name=?", (option,))
    status, body, _ = save("")
    assert status == 302, (status, re.findall(r"<div class=\"container\">(.*?)</div>", body, re.S))
    browser("default")
    print("Default background sent zero resource requests; cat ears and right-aligned button rendered")
    local = "/usr/themes/NekoEcho/assets/images/articles_background.webp"
    assert save(local)[0] == 302
    assert "img-src 'self' http: https: data:;" in call(confirm)[2]["Content-Security-Policy"]
    browser("image", local)
    print("Configured background loaded without Referer; no other resources loaded, cross-context confirmation still worked")

    image = (runtime / "site" / local.lstrip("/")).read_bytes()
    requests = []

    class ImageServer(BaseHTTPRequestHandler):
        def do_GET(self):
            requests.append((self.path, self.headers.get("Referer")))
            self.send_response(200)
            self.send_header("Content-Type", "image/webp")
            self.send_header("Content-Length", str(len(image)))
            self.end_headers()
            self.wfile.write(image)

    with ThreadingHTTPServer(("127.0.0.1", 0), ImageServer) as server:
        worker = Thread(target=server.serve_forever, daemon=True)
        worker.start()
        try:
            external = f"http://127.0.0.1:{server.server_port}/background.webp"
            assert save(external)[0] == 302
            assert values()["confirmationBackgroundUrl"] == external
            assert external in call(confirm)[1]
            assert not requests, "PHP must only render the URL"
            browser("external-image", external)
            assert requests and all(path == "/background.webp" and referer is None for path, referer in requests)
            print("The browser loaded the cross-origin image without Referer; confirmation and manual comment retry succeeded")
        finally:
            server.shutdown()
            worker.join()
finally:
    with db:
        db.execute("UPDATE typecho_options SET value=? WHERE name=?", (json.dumps(original), option))
