"""Loopback-only SMTP sink. Retains only envelope counts for .test addresses."""
import socketserver
from pathlib import Path

OUT = Path(__file__).parent / ".runtime" / "smtp.log"


class Sink(socketserver.StreamRequestHandler):
    def handle(self):
        self.wfile.write(b"220 localhost fixture\r\n")
        recipient = None
        data = False
        auth = False
        message = bytearray()
        for line in self.rfile:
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
                reply = b"250 accepted"
            elif command.startswith((b"EHLO ", b"HELO ")):
                reply = b"250-localhost\r\n250 AUTH PLAIN"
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


with Server(("127.0.0.1", 18663), Sink) as server:
    server.serve_forever()
