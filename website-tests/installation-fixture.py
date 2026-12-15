"""Stand-in for address standardisation. Used only on the CI runner."""
import json
from http.server import BaseHTTPRequestHandler, HTTPServer

class Handler(BaseHTTPRequestHandler):
    def do_POST(self):
        assert self.headers.get("Authorization") == "Token test-token"
        assert self.headers.get("X-Secret") == "test-secret"
        address, = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        km = int(address.split()[-1])
        result = dict(result=address, qc=0, qc_geo=0, house="2",
                      beltway_hit="OUT_MKAD" if km else "IN_MKAD",
                      beltway_distance=str(km) if km else None)
        if km == 99:
            result["qc_geo"] = 4
        if km == 98:
            result["beltway_hit"] = None
        self.send_response(200)
        self.end_headers()
        self.wfile.write(json.dumps([result]).encode())

HTTPServer(("127.0.0.1", 4202), Handler).serve_forever()
