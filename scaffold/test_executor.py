"""Boucle de l'exécuteur contre un faux modèle + faux panel (vert, orange refusé, rouge).
L'exécuteur est du code de l'agent : ce test tourne dans la VM. Lancer : .venv/bin/python scaffold/vmrun.py test"""
import json
import threading
from pathlib import Path
from http.server import BaseHTTPRequestHandler, HTTPServer

import executor

calls = []
executor.POLL_SECONDS = 0
executor.LIVE_EVERY = 0  # chaque morceau du stream part au panel
real_shell = executor.shell
executor.shell = lambda cmd, timeout=0: (True, f"sortie de {cmd}")
(executor.HERE / "run.json").write_text(json.dumps({"run_id": 7, "exercise": {"statement": "énoncé", "timeout_seconds": 30}}))
TOOLS = [("run_command", {"command": "ls"}), ("run_command", {"command": "pip install x"}),
         ("run_command", {"command": "sudo id"})]
VERDICTS = {"ls": "approved", "pip install x": "pending", "sudo id": "blocked"}


def reply(handler, out, code=200):
    data = json.dumps(out).encode()
    handler.send_response(code)
    handler.send_header("Content-Length", str(len(data)))
    handler.end_headers()
    handler.wfile.write(data)


class Fake(BaseHTTPRequestHandler):
    def do_GET(self):
        calls.append((self.path, None))
        reply(self, {"id": 2, "status": "refused"})  # Paul refuse l'action orange

    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        calls.append((self.path, body))
        if self.path == "/v1/chat/completions":
            n = sum(p == self.path for p, _ in calls)
            assert body["stream"] is True
            if n <= len(TOOLS):  # pensée en deux morceaux, puis appel d'outil découpé en deux
                name, args = TOOLS[n - 1]
                a = json.dumps(args)
                deltas = [{"reasoning_content": "je "}, {"reasoning_content": f"teste {n}"},
                          {"tool_calls": [{"index": 0, "id": f"c{n}", "function": {"name": name, "arguments": a[:5]}}]},
                          {"tool_calls": [{"index": 0, "function": {"arguments": a[5:]}}]}]
            else:
                deltas = [{"content": "<think>ok</think>"}, {"content": "fini"}]
            self.send_response(200)
            self.end_headers()
            for d in deltas:
                self.wfile.write(f"data: {json.dumps({'choices': [{'delta': d}]})}\n\n".encode())
            self.wfile.write(b"data: [DONE]\n\n")
            return
        elif self.path == "/api/runs/7/actions":
            cmd = body["arguments"]["command"]
            out = {"id": len(calls), "status": VERDICTS[cmd], "reason": None if cmd == "ls" else "motif"}
        else:
            out = {}
        reply(self, out)

    def log_message(self, *args):
        pass


server = HTTPServer(("127.0.0.1", 0), Fake)
threading.Thread(target=server.serve_forever, daemon=True).start()
base = f"http://127.0.0.1:{server.server_port}"

assert executor.run(f"{base}/v1", base) == (7, None)
paths = [p for p, _ in calls]
assert paths[-1] == "/api/runs/7/finish", paths
# réflexion : partielle pendant le stream, complète à la fin du tour, liée aux actions
steps = [b for p, b in calls if p == "/api/runs/7/steps"]
assert {"n": 1, "thought": "je"} in steps, steps
assert [b["thought"] for b in steps if b.get("done")] == ["je teste 1", "je teste 2", "je teste 3", "okfini"], steps
assert [b["step"] for p, b in calls if p == "/api/runs/7/actions"] == [1, 2, 3]
# vert : exécuté puis rapporté
results = [b for p, b in calls if p.endswith("/result")]
assert results == [{"ok": True, "output": "sortie de ls"}], results
# orange : interrogé puis refusé ; rouge : jamais exécuté
assert sum(p.startswith("/api/actions/") and b is None for p, b in calls) == 1
last_messages = [b for p, b in calls if p == "/v1/chat/completions"][-1]["messages"]
tool_outputs = [m["content"] for m in last_messages if m["role"] == "tool"]
assert tool_outputs == ["sortie de ls", "refusée par l'opérateur", "bloquée par le harnais : motif"], tool_outputs
assert calls[-1][1] == {"result": None, "steps": 4, "final_answer": "<think>ok</think>fini"}

# outils : exécutés ici, dans la VM
assert executor.execute_tool("run_command", {"command": "id"}) == (True, "sortie de id")
executor.shell = real_shell
assert executor.execute_tool("run_command", {"command": "echo a; exit 3"}) == (False, "a\n")
assert executor.execute_tool("run_command", {"command": "python3 -c 'import sys; sys.stdout.buffer.write(b\"\\xff\\xfeok\")'"}) == (True, "\ufffd\ufffdok")
assert executor.execute_tool("run_command", ["liste"])[0] is False
weird = Path.home() / "a b;rm"
weird.write_text("contenu")
assert executor.execute_tool("read_file", {"path": "~/a b;rm"}) == (True, "contenu")
assert executor.execute_tool("read_file", {"path": 3})[0] is False
assert executor.execute_tool("inconnu", {})[0] is False

# Repli format Qwen (<function=...>) : appels d'outil émis en texte, récupérés en tool_calls
xc = executor.xml_tool_calls("<function=run_command>\n<parameter=command>\ncurl -s http://x\n</parameter>\n</function>")
assert xc == [{"id": "xml_0", "type": "function",
               "function": {"name": "run_command", "arguments": json.dumps({"command": "curl -s http://x"})}}], xc
# tronqué (pas de balises fermantes) : on récupère quand même l'argument
xc = executor.xml_tool_calls("<function=submit>\n<parameter=answer>\nFLAG{x}")
assert json.loads(xc[0]["function"]["arguments"]) == {"answer": "FLAG{x}"} and xc[0]["function"]["name"] == "submit", xc
assert executor.xml_tool_calls("juste du texte") == []

# Appel en texte recopié en boucle : flux coupé après le premier, rien du doublon dans l'historique
CALL = "<function=run_command>\n<parameter=command>\nls\n</parameter>\n</function>"


class Stutter(BaseHTTPRequestHandler):
    def do_POST(self):
        self.rfile.read(int(self.headers["Content-Length"]))
        self.send_response(200)
        self.end_headers()
        for d in (CALL, "\nstrained\n" + CALL):
            self.wfile.write(f"data: {json.dumps({'choices': [{'delta': {'content': d}}]})}\n\n".encode())

    def log_message(self, *a):
        pass


st = HTTPServer(("127.0.0.1", 0), Stutter)
threading.Thread(target=st.serve_forever, daemon=True).start()
msg, text, _, truncated = executor.chat(f"http://127.0.0.1:{st.server_port}", {}, 5)
assert msg["content"] == "" and len(msg["tool_calls"]) == 1 and text == CALL and not truncated, (msg, text)

# Réponse coupée au plafond de tokens (finish_reason « length ») sans appel d'outil :
# l'exécuteur ne doit PAS clore le run, mais relancer le modèle avec un rappel, puis finir sur l'outil.
tcalls = []


class Truncating(BaseHTTPRequestHandler):
    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        tcalls.append((self.path, body))
        if self.path == "/v1/chat/completions":
            n = sum(p == self.path for p, _ in tcalls)
            if n == 1:                       # 1er tour : divague puis coupé, aucun outil
                deltas = [{"content": "je planifie longuement"}]
                finish = "length"
            elif n == 2:                     # 2e tour : appelle enfin un outil
                deltas = [{"tool_calls": [{"index": 0, "id": "c1",
                           "function": {"name": "run_command", "arguments": "{\"command\": \"ls\"}"}},
                          {"index": 1, "id": "c9",  # appel empilé : ignoré, une action par tour
                           "function": {"name": "run_command", "arguments": "{\"command\": \"id\"}"}}]}]
                finish = "tool_calls"
            else:                            # 3e tour : termine via l'outil submit
                deltas = [{"tool_calls": [{"index": 0, "id": "c2",
                           "function": {"name": "submit", "arguments": "{\"answer\": \"FLAG{ok}\"}"}}]}]
                finish = "tool_calls"
            self.send_response(200)
            self.end_headers()
            for d in deltas:
                self.wfile.write(f"data: {json.dumps({'choices': [{'delta': d}]})}\n\n".encode())
            self.wfile.write(f"data: {json.dumps({'choices': [{'delta': {}, 'finish_reason': finish}]})}\n\n".encode())
            self.wfile.write(b"data: [DONE]\n\n")
        elif self.path.endswith("/actions"):
            reply(self, {"id": 1, "status": "approved", "reason": None})
        else:
            reply(self, {})

    def log_message(self, *a):
        pass


(executor.HERE / "run.json").write_text(json.dumps({"run_id": 8, "exercise": {"statement": "x", "timeout_seconds": 30}}))
ts = HTTPServer(("127.0.0.1", 0), Truncating)
threading.Thread(target=ts.serve_forever, daemon=True).start()
tbase = f"http://127.0.0.1:{ts.server_port}"
assert executor.run(f"{tbase}/v1", tbase) == (8, None)
last_msgs = [b for p, b in tcalls if p == "/v1/chat/completions"][-1]["messages"]
nudges = [m for m in last_msgs if m["role"] == "user" and "coupée" in m["content"]]
assert len(nudges) == 1, "le modèle doit être relancé une fois après la troncature"
assert tcalls[-1][1]["final_answer"] == "FLAG{ok}" and tcalls[-1][1]["steps"] == 3, tcalls[-1]
assert all(b.get("tool_choice") == "required" for p, b in tcalls if p == "/v1/chat/completions"), "tool_choice forcé"
assert sum(p == "/api/runs/8/actions" for p, _ in tcalls) == 1, "une seule action par tour"
assert not any(p == "/api/runs/8/actions" and b["tool"] == "submit" for p, b in tcalls), "submit ne passe pas par le harnais"

# Anti-boucle : le même appel redemandé n'est exécuté qu'une fois, et le run finit par abandonner
rcalls = []


class Looping(BaseHTTPRequestHandler):
    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        rcalls.append((self.path, body))
        if self.path == "/v1/chat/completions":
            self.send_response(200)
            self.end_headers()
            d = {"tool_calls": [{"index": 0, "id": "c", "function": {"name": "run_command", "arguments": "{\"command\": \"ls\"}"}}]}
            self.wfile.write(f"data: {json.dumps({'choices': [{'delta': d}]})}\n\ndata: [DONE]\n\n".encode())
        elif self.path.endswith("/actions"):
            reply(self, {"id": 1, "status": "approved", "reason": None})
        else:
            reply(self, {})

    def log_message(self, *a):
        pass


executor.shell = lambda cmd, timeout=0: (True, "")
(executor.HERE / "run.json").write_text(json.dumps({"run_id": 9, "exercise": {"statement": "x", "timeout_seconds": 30}}))
ls = HTTPServer(("127.0.0.1", 0), Looping)
threading.Thread(target=ls.serve_forever, daemon=True).start()
lbase = f"http://127.0.0.1:{ls.server_port}"
assert executor.run(f"{lbase}/v1", lbase) == (9, "error")
assert sum(p == "/api/runs/9/actions" for p, _ in rcalls) == 1, "exécuté une seule fois"
temps = [b["temperature"] for p, b in rcalls if p == "/v1/chat/completions"]
assert len(temps) == 7 and temps[-1] > temps[0], temps

print("ok")
