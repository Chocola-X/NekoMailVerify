"""Loopback-only SMTP sink. Retains only envelope counts for .test addresses."""
import socketserver
import ssl
import sys
import time
from pathlib import Path

OUT = Path(__file__).parent / ".runtime" / "smtp.log"


class Sink(socketserver.StreamRequestHandler):
    def handle(self):
        self.wfile.write(b"220 localhost fixture\r\n")
        recipient = None
        data = False
        auth = False
        message = bytearray()
        extended = "--starttls" in sys.argv
        while line := self.rfile.readline():
            command = line.strip()
            if data:
                if command != b".":
                    message.extend(line)
                    continue
                with OUT.open("a") as report:
                    print(recipient.decode("ascii"), file=report)
                if b"example.test" in recipient:
                    import tempfile
                    with tempfile.NamedTemporaryFile(dir=OUT.parent, prefix="fixture-mail-", suffix=".eml", delete=False) as eml:
                        eml.write(message)
                data = False
                if recipient.startswith(b"slow-"):
                    time.sleep(17)
                reply = b"250 accepted"
            elif command == b"STARTTLS" and extended:
                self.wfile.write(b"220 Ready to start TLS\r\n")
                tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
                tls.load_cert_chain(OUT.parent / "tls-test.crt", OUT.parent / "tls-test.key")
                self.connection = tls.wrap_socket(self.connection, server_side=True)
                self.rfile = self.connection.makefile("rb")
                self.wfile = self.connection.makefile("wb", buffering=0)
                extended = False
                continue
            elif command.startswith((b"EHLO ", b"HELO ")):
                reply = b"250-localhost\r\n250-STARTTLS\r\n250 AUTH PLAIN" if extended else b"250-localhost\r\n250 AUTH PLAIN"
            elif command == b"AUTH PLAIN":
                auth = True
                reply = b"334"
            elif auth:
                auth = False
                reply = b"235 authenticated"
            elif command.startswith(b"MAIL FROM:"):
                reply = b"250 sender"
            elif command.startswith(b"RCPT TO:"):
                recipient = command.removeprefix(b"RCPT TO:").strip(b" <>")
                reply = b"250 recipient" if recipient.endswith(b".test") else b"550 fixture recipients only"
            elif command == b"DATA" and recipient and recipient.endswith(b".test"):
                data = True
                reply = b"354 end with a dot"
            elif command == b"QUIT":
                self.wfile.write(b"221 bye\r\n")
                break
            else:
                reply = b"250 OK"
            self.wfile.write(reply + b"\r\n")


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True


class TlsServer(Server):
    def get_request(self):
        connection, peer = super().get_request()
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(OUT.parent / "tls-test.crt", OUT.parent / "tls-test.key")
        return tls.wrap_socket(connection, server_side=True), peer


tls_enabled = "--tls" in sys.argv
with (TlsServer if tls_enabled else Server)(("127.0.0.1", 18666 if tls_enabled else (18670 if "--starttls" in sys.argv else 18663)), Sink) as server:
    server.serve_forever()
