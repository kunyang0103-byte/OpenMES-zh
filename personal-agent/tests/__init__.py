"""仅监听临时回环端口。所有认证材料均由每个测试即时生成。"""

import json
import secrets
import threading
from contextlib import contextmanager
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from types import SimpleNamespace
from urllib.parse import parse_qs, urlsplit


def synthetic():
    return secrets.token_hex(16)


@contextmanager
def local_api(dispatch):
    calls = []

    class Handler(BaseHTTPRequestHandler):
        def handle_call(self):
            url = urlsplit(self.path)
            raw = self.rfile.read(int(self.headers.get("Content-Length", "0")))
            call = SimpleNamespace(method=self.command, path=url.path, query=parse_qs(url.query),
                                   headers=self.headers, raw=raw,
                                   body=json.loads(raw) if raw and self.headers.get_content_type()
                                   == "application/json" else None)
            calls.append(call)
            response = dispatch(call)
            if isinstance(response, tuple):
                status, result, headers = response
            else:
                status, result, headers = 200, response, {}
            payload = result if isinstance(result, bytes) else json.dumps(result).encode()
            self.send_response(status)
            self.send_header("Content-Length", str(len(payload)))
            self.send_header("Content-Type", headers.get("Content-Type", "application/json"))
            for key, value in headers.items():
                if key != "Content-Type":
                    self.send_header(key, value)
            self.end_headers()
            self.wfile.write(payload)

        do_GET = do_PUT = do_POST = handle_call

        def log_message(self, *args):
            pass

    class LocalServer(ThreadingHTTPServer):
        request_queue_size = 32

    with LocalServer(("localhost", 0), Handler) as httpd:
        thread = threading.Thread(target=httpd.serve_forever, kwargs={"poll_interval": 0.02}, daemon=True)
        thread.start()
        try:
            yield f"http://localhost:{httpd.server_port}", calls
        finally:
            httpd.shutdown()
            thread.join()
