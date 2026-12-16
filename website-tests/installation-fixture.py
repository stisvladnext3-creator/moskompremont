"""Stand-in for address standardisation. Used only on the CI runner."""
import json
from http.server import BaseHTTPRequestHandler, HTTPServer

class Handler(BaseHTTPRequestHandler):
    def do_POST(self):
        assert self.headers.get("Authorization") == "Token test-token"
        request = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        if self.path == '/suggest':
            assert not self.headers.get("X-Secret")
            assert request['locations'] == [{'kladr_id': '77'}, {'kladr_id': '50'}]
            data = {'house': '4', 'region_kladr_id': '7700000000000'}
            choice = {'data': data, 'value': 'г Москва, ул Примерная, д 4 к 2'}
            results = [choice, choice, {'value': 'Недостаточно данных', 'data': {}},
                       {'value': 'В другом регионе', 'data': dict(data, region_kladr_id='7800000000000')}]
            if request['query'] not in ['улица Примерная, 4, корпус 2', 'Примерная, 4, корпус 2']:
                results = []
            if request['query'] == 'г Москва, ул Неточная, д 4, корпус 2':
                results = [{'data': data, 'value': 'г Москва, ул Неточная, д 4 к 2'}]
            self.send_response(200)
            self.end_headers()
            self.wfile.write(json.dumps({'suggestions': results}).encode())
            return
        assert self.headers.get("X-Secret") == "test-secret"
        address, = request
        assert not address.startswith("улица ")
        km = 5 if address == 'г Москва, ул Примерная, д 4, корпус 2' else int(address.split()[-1])
        result = dict(result=address, qc=0, qc_geo=0, house="2",
                      beltway_hit="OUT_MKAD" if km else "IN_MKAD",
                      beltway_distance=str(km) if km else None)
        if address.startswith("Примерная,"):
            result["qc"] = 1
        if 'Неточная' in address:
            result["qc_geo"] = 2
        if km == 99:
            result["qc_geo"] = 4
        if km == 98:
            result["beltway_hit"] = None
        self.send_response(200)
        self.end_headers()
        self.wfile.write(json.dumps([result]).encode())

HTTPServer(("127.0.0.1", 4202), Handler).serve_forever()
