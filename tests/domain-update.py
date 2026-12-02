"""Test fixed HTTPS updates with an isolated copy pointing to a local TLS source."""
from hashlib import sha256
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import shutil
import ssl
from subprocess import run
import threading

plugin = Path(__file__).resolve().parent.parent
runtime = plugin / "tests/.runtime"
root = runtime / "domain-tests"
cert = runtime / "tls-test.crt"
(root / "src").mkdir(parents=True, exist_ok=True)
(root / "data").mkdir(exist_ok=True)
shutil.copyfile(plugin / "data/disposable-bundled.php", root / "data/disposable-bundled.php")
payload = b"".join(f"temporary-{i}.example.test\n".encode() for i in range(1200))
reply = (200, payload)


class Source(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        assert self.path == "/fixed.conf"
        self.send_response(reply[0])
        self.send_header("Content-Length", str(len(reply[1])))
        self.end_headers()
        try:
            self.wfile.write(reply[1])
        except (BrokenPipeError, ssl.SSLError):
            pass


with ThreadingHTTPServer(("127.0.0.1", 0), Source) as source:
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(cert, runtime / "tls-test.key")
    source.socket = context.wrap_socket(source.socket, server_side=True)
    thread = threading.Thread(target=source.serve_forever, daemon=True)
    thread.start()
    unit = (plugin / "src/EmailPolicy.php").read_text().replace(
        "https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/main/disposable_email_blocklist.conf",
        f"https://127.0.0.1:{source.server_port}/fixed.conf",
    )
    unit = unit.replace("Domain update download failed');", "Domain update download failed: ' . curl_error($download));")
    (root / "src/EmailPolicy.php").write_text(unit)
    execute = ["php", "-d", f"curl.cainfo={cert}", "-r",
               'require "src/EmailPolicy.php"; try { TypechoPlugin\\NekoMailVerify\\EmailPolicy::update(); } catch (Throwable $error) { fwrite(STDERR, $error->getMessage() . PHP_EOL); exit(2); }']
    assert run(execute, cwd=root).returncode == 0
    snapshot = root / "data/disposable-updated.php"
    current = sha256(snapshot.read_bytes()).digest()
    for label, response in [("empty", (200, b"")), ("oversized", (200, b"x" * 540000)),
                            ("bad format", (200, b"https://bad.example\n")), ("unavailable", (503, b"unavailable"))]:
        reply = response
        assert run(execute, cwd=root).returncode == 2, label
        assert sha256(snapshot.read_bytes()).digest() == current, label
        print(f"{label}: rejected; previous updated snapshot byte-identical")
    source.shutdown()
