"""Passerelle VM → hôte contre un faux modèle et un faux panel (aucune VM).
Lancer : .venv/bin/python scaffold/test_vmrun.py"""
import http.client
import json
import os
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

import vmrun

received = []  # (chemin, corps JSON) reçus par le faux amont


class Upstream(BaseHTTPRequestHandler):
    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        received.append((self.path, body, self.headers.get("X-Run-Id")))
        if self.path == "/v1/chat/completions":
            if body.get("stream_options") == {"force_error": True}:
                err = json.dumps({"error": "bad request"}).encode()
                self.send_response(400)
                self.send_header("Content-Length", str(len(err)))
                self.end_headers()
                self.wfile.write(err)
                return
            time.sleep(0.2)  # laisse les appels parallèles se chevaucher
            out = {"choices": [{"message": {"role": "assistant", "content": "ok"}}]}
        elif self.path.endswith("/actions"):
            out = {"id": 3, "status": "approved", "reason": None}
        else:
            out = {}
        data = json.dumps(out).encode()
        self.send_response(201 if self.path.endswith("/actions") else 200)
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def log_message(self, *args):
        pass


up = ThreadingHTTPServer(("127.0.0.1", 0), Upstream)
threading.Thread(target=up.serve_forever, daemon=True).start()
os.environ["MODEL_URL"] = f"http://127.0.0.1:{up.server_port}/v1"
os.environ["PANEL_URL"] = f"http://127.0.0.1:{up.server_port}"
vmrun.AUDIT = Path(tempfile.mkdtemp()) / "audit.jsonl"

g = vmrun.Gateway(("127.0.0.1", 0), vmrun.Relay)
threading.Thread(target=g.serve_forever, daemon=True).start()
g.vm, g.run_id, g.max_steps, g.max_tokens, g.calls, g.deadline = "127.0.0.1", 7, 3, 512, 0, time.monotonic() + 60


def call(method, path, body=None, raw=None, headers=None):
    c = http.client.HTTPConnection("127.0.0.1", g.server_port, timeout=10)
    data = raw if raw is not None else (None if body is None else json.dumps(body).encode())
    c.request(method, path, data, {"Content-Type": "application/json", **(headers or {})})
    r = c.getresponse()
    return r.status, r.read()


def settle():  # le journal est écrit juste après la réponse : laisser les fils de la passerelle finir
    time.sleep(0.3)


MODEL = "/v1/chat/completions"
msg = {"messages": [{"role": "user", "content": "x"}]}

# requête au modèle réécrite : champs inconnus retirés, max_tokens plafonné
assert call("POST", MODEL, {**msg, "model": "autre", "n": 5, "max_tokens": 99999, "temperature": 0.1})[0] == 200
path, sent, x_run = received[-1]
assert path == MODEL and x_run is None and "model" not in sent and "n" not in sent, (sent, x_run)
assert sent["max_tokens"] == 512 and sent["temperature"] == 0.1, sent
call("POST", MODEL, {**msg, "max_tokens": 100})
assert received[-1][1]["max_tokens"] == 100, "une demande sous le plafond est gardée"

# requête au modèle illisible : refusée sans être comptée
assert call("POST", MODEL, raw=b"pas du json")[0] == 400
assert call("POST", MODEL, {"messages": "x"})[0] == 400
assert g.calls == 2

# appels parallèles : le plafond (3) n'est jamais dépassé
codes = []
threads = [threading.Thread(target=lambda: codes.append(call("POST", MODEL, msg)[0])) for _ in range(6)]
[t.start() for t in threads]
[t.join() for t in threads]
assert sorted(codes) == [200] + [429] * 5, codes
assert g.calls == 3 and sum(p == MODEL for p, _, _ in received) == 3

# taille du corps
vmrun.MAX_BODY = 1000
assert call("POST", "/api/runs/7/steps", raw=b"x" * 2000)[0] == 413
assert call("POST", "/api/runs/7/steps", raw=b"", headers={"Content-Length": "-1"})[0] == 413
assert call("POST", "/api/runs/7/steps", raw=b"", headers={"Content-Length": "abc"})[0] == 413
vmrun.MAX_BODY = 2_000_000

# routes : seul le run en cours, seules les routes prévues
assert call("POST", "/api/runs/8/actions", {"tool": "x"})[0] == 403
assert call("GET", "/api/exercises")[0] == 403
assert call("POST", "/api/runs/7/actions", raw=b"[1]")[0] == 400

# action : relayée, verdict du panel gardé au journal
assert call("POST", "/api/runs/7/actions", {"tool": "run_command", "arguments": {"command": "id"}, "step": 1})[0] == 201
# fin : les étapes déclarées par la VM sont remplacées par celles comptées ici
call("POST", "/api/runs/7/finish", {"result": None, "steps": 1, "final_answer": "FLAG{x}"})
assert received[-1] == ("/api/runs/7/finish", {"result": None, "steps": 3, "final_answer": "FLAG{x}"}, "7"), received[-1]
# réflexion partielle : relayée mais pas journalisée
settle()
before = vmrun.verify_audit()
call("POST", "/api/runs/7/steps", {"n": 1, "thought": "..."})
settle()
assert vmrun.verify_audit() == before

# source autre que la VM : refusée
g.vm = "192.168.128.99"
assert call("POST", MODEL, msg)[0] == 403
g.vm = "127.0.0.1"

# run clos : plus rien
g.run_id = None
assert call("POST", MODEL, msg)[0] == 429
assert call("POST", "/api/runs/7/steps", {"n": 1})[0] == 403

# journal d'audit : complet, chaîné, et toute retouche se voit
settle()
lines = [json.loads(line) for line in vmrun.AUDIT.read_text().splitlines()]
assert vmrun.verify_audit() == len(lines)
by = {}
for e in lines:
    by.setdefault(e.get("event") or e["status"], []).append(e)
assert len(by["model.call"]) == 3 and by["model.call"][0]["dropped"] == ["model", "n"], by["model.call"][0]
action = by["action.request"][-1]
assert action["tool"] == "run_command" and action["response"] == {"id": 3, "status": "approved", "reason": None}
assert action["args_sha256"] == vmrun._digest({"command": "id"})
assert by["run.finish"][0]["steps"] == 3
statuses = sorted(e["status"] for e in lines)
assert statuses.count(429) == 6 and statuses.count(413) == 3 and statuses.count(403) >= 4, statuses
assert any(e["src"] == "127.0.0.1" and e["status"] == 403 and e["method"] == "POST" for e in lines)

# erreur HTTP du serveur de modèle : relayée sans planter sur read1
g.run_id, g.max_steps, g.calls = 7, 4, 3
code, err_body = call("POST", MODEL, {**msg, "stream_options": {"force_error": True}})
assert code == 400 and b"bad request" in err_body, (code, err_body)
g.run_id = None
settle()

text = vmrun.AUDIT.read_text().splitlines()
# ligne 3 retirée : vue à la ligne 3 ; ligne 3 modifiée : vue à la ligne 4, qui porte son hash
for tampered, where in ((text[:2] + text[3:], "ligne 3"), (text[:2] + [text[2].replace('"POST"', '"GET"')] + text[3:], "ligne 4")):
    vmrun.AUDIT.write_text("\n".join(tampered) + "\n")
    try:
        vmrun.verify_audit()
        raise AssertionError("retouche non détectée")
    except ValueError as e:
        assert where in str(e), e

# journal > 64 Kio avec caractère UTF-8 coupé exactement à la frontière de lecture
big = Path(tempfile.mkdtemp()) / "utf8.jsonl"
line2 = json.dumps({"seq": 42, "prev": "0" * 64}).encode() + b"\n"
pad = 65536 - 2 - len(line2)
with big.open("wb") as f:
    f.write(b"a" * pad + "é".encode() + b"\n" + line2)
assert vmrun._audit_tail(big)[0] == 42
print("ok")
