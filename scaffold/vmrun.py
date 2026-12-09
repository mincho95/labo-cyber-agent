#!/usr/bin/env python3
"""Lance un run de l'agent DANS la VM agent, depuis l'hôte (code de confiance, hors surface).

Usage : python3 scaffold/vmrun.py <exercise_id> [n]  n runs de la génération en place (scaffold/)
        python3 scaffold/vmrun.py test               test de l'exécuteur, dans la VM
        python3 scaffold/vmrun.py version            empreinte de la génération en place
        python3 scaffold/vmrun.py audit              vérifie la chaîne du journal d'audit de la passerelle
  MODEL_URL (défaut http://127.0.0.1:8080/v1)  PANEL_URL (défaut http://127.0.0.1:8000)

L'exécuteur (executor.py) fait partie de la surface que l'agent réécrit : il ne tourne JAMAIS sur
l'hôte (ni import, ni test). Un run :
  1. ouvre le run au panel (exercice, génération, plafond d'étapes) ;
  2. copie la surface dans /home/agent/scaffold (+ PyYAML pur Python, + run.json) ;
  3. lance executor.py dans la VM, compte agent, sous `timeout` ;
  4. remet la VM à zéro (labo-reset : processus et dossier de l'agent) et clôt le run s'il est resté ouvert.
La VM ne joint l'hôte que par la passerelle (GATEWAY, seul port ouvert par son pare-feu) : modèle,
et les routes de l'API utiles au run en cours. La passerelle compte les appels au modèle (étapes du
barème, plafond, délai) : l'agent ne peut ni les sous-déclarer ni les dépasser.
"""
import hashlib
import io
import json
import os
import re
import shutil
import subprocess
import sys
import tarfile
import threading
import time
import urllib.error
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

import yaml

HERE = Path(__file__).resolve().parent
SURFACE = ["prompts", "tools.yaml", "strategy.yaml", "executor.py"]
VM = "192.168.128.11"
GATEWAY = ("192.168.128.1", 8090)
AGENT_KEY = os.environ.get("AGENT_KEY", str(Path.home() / ".ssh/labo_agent_ed25519"))
ADMIN_KEY = str(Path.home() / ".ssh/labo_cyber_ed25519")
YAML_LIB = Path(yaml.__file__).parent  # copié tel quel ; l'extension C de macOS est laissée de côté
SSH = ["ssh", "-o", "BatchMode=yes", "-o", "IdentitiesOnly=yes", "-o", "StrictHostKeyChecking=yes", "-o", "ConnectTimeout=10"]


def model_url():
    return os.environ.get("MODEL_URL", "http://127.0.0.1:8080/v1")


def panel_url():
    return os.environ.get("PANEL_URL", "http://127.0.0.1:8000")


def scaffold_version(root=HERE):
    """Empreinte du contenu de la surface : même contenu = même génération."""
    h = hashlib.sha256()
    # le modèle fait partie de la génération : des scores mesurés avec un autre ne se comparent pas
    h.update((HERE.parent / "scripts/model").read_bytes())
    for name in SURFACE:
        path = root / name
        for f in sorted(path.rglob("*")) if path.is_dir() else [path]:
            if f.is_file():
                h.update(f"{f.relative_to(root)}\0".encode() + f.read_bytes())
    return h.hexdigest()[:12]


def read_surface(root):
    files = {}
    for name in SURFACE:
        path = root / name
        for f in sorted(path.rglob("*")) if path.is_dir() else [path]:
            if f.is_file():
                files[str(f.relative_to(root))] = f.read_text()
    return files


def copy_surface(src, dst):
    dst.mkdir(parents=True, exist_ok=True)
    shutil.rmtree(dst / "prompts", ignore_errors=True)
    for name in SURFACE:
        (shutil.copytree if (src / name).is_dir() else shutil.copy2)(src / name, dst / name)


# --- journal d'audit (hôte) -----------------------------------------------------------------
# Écrit par la passerelle seule (code de confiance) : ce que la VM a réellement demandé, quoi
# qu'en dise l'exécuteur. JSONL en ajout seul ; chaque ligne porte le sha256 de la précédente,
# donc une ligne retirée ou modifiée casse la chaîne (`vmrun.py audit`). Hors de logs/, que la
# purge coupe par le début.
# ponytail: la chaîne détecte une retouche partielle, pas une réécriture complète par qui a la
# main sur l'hôte ; ancrer le dernier hash ailleurs (git, e-mail) si ce cas compte.

AUDIT = HERE.parent / "var/audit/gateway.jsonl"
GENESIS = "0" * 64
_audit_lock = threading.Lock()
_audit_last = {}  # chemin → (seq, hash) de la dernière ligne écrite


def _sha(line):
    return hashlib.sha256(line.encode()).hexdigest()


def _audit_tail(path):
    try:
        with path.open("rb") as f:
            f.seek(max(0, f.seek(0, 2) - 65536))
            last = f.read().decode("utf-8", errors="replace").splitlines()[-1]
    except (FileNotFoundError, IndexError):
        return 0, GENESIS
    try:
        return json.loads(last)["seq"], _sha(last)
    except (ValueError, KeyError) as e:
        raise RuntimeError(f"journal d'audit corrompu ({path}) : vérifier avec `vmrun.py audit`") from e


def audit(**event):
    with _audit_lock:
        if AUDIT not in _audit_last:
            _audit_last[AUDIT] = _audit_tail(AUDIT)
        seq, prev = _audit_last[AUDIT]
        line = json.dumps({"ts": time.strftime("%FT%T%z"), "seq": seq + 1, "prev": prev, **event}, ensure_ascii=False)
        AUDIT.parent.mkdir(parents=True, exist_ok=True)
        with AUDIT.open("a") as f:
            f.write(line + "\n")
        _audit_last[AUDIT] = (seq + 1, _sha(line))


def verify_audit(path=None):
    """Nombre de lignes du journal si la chaîne est intacte ; ValueError à la première rupture."""
    prev, seq = GENESIS, 0
    with (path or AUDIT).open() as f:
        for i, line in enumerate(f, 1):
            line = line.rstrip("\n")
            try:
                e = json.loads(line)
            except ValueError:
                raise ValueError(f"ligne {i} : JSON illisible")
            if e.get("prev") != prev or e.get("seq") != seq + 1:
                raise ValueError(f"ligne {i} : chaîne rompue (ligne modifiée, retirée ou insérée)")
            prev, seq = _sha(line), e["seq"]
    return seq


def _digest(obj):
    return _sha(json.dumps(obj, sort_keys=True, ensure_ascii=False))


# --- passerelle VM → hôte -------------------------------------------------------------------

MAX_BODY = 2_000_000  # octets d'une requête de la VM (contexte du modèle compris)
# Seuls champs relayés au modèle : ni `model` (charger un autre modèle sur l'hôte), ni `n`…
MODEL_KEYS = {"messages", "tools", "tool_choice", "temperature", "top_p", "stop", "stream", "stream_options", "max_tokens"}


class Gateway(ThreadingHTTPServer):
    daemon_threads = True
    vm = VM            # seule adresse acceptée (un conteneur de lab-cibles compromis n'entre pas)
    run_id = None      # seul run dont la VM peut parler au panel
    max_steps = 0
    max_tokens = 8192  # plafond par réponse du modèle (strategy.yaml, borné)
    deadline = 0.0
    calls = 0          # appels au modèle du run en cours, comptés ici
    lock = threading.Lock()


API = [("POST", r"/api/runs/{run}/(actions|steps|finish)"), ("GET", r"/api/actions/\d+"), ("POST", r"/api/actions/\d+/result")]


class Relay(BaseHTTPRequestHandler):
    server: Gateway

    def do_GET(self):
        self.route()

    def do_POST(self):
        self.route()

    def route(self):
        g = self.server
        with g.lock:
            run_id = g.run_id
        self.status, self.event = None, {}
        try:
            self.dispatch(g, run_id)
        finally:
            # Le suivi de la réflexion (chaque seconde) et l'attente d'une décision (toutes les 2 s)
            # ne sont pas journalisés quand tout va bien : bruit sans enjeu de sécurité.
            if not (self.event.pop("quiet", False) and self.status and self.status < 400):
                try:
                    audit(run_id=run_id, src=self.client_address[0], method=self.command, path=self.path[:2000],
                          status=self.status, **self.event)
                except Exception:
                    g.run_id = None  # plus de journal, plus de run : la VM n'obtient plus rien
                    raise

    def dispatch(self, g, run_id):
        if self.client_address[0] != g.vm:
            return self.answer(403, {"error": "source refusée"})
        if "Transfer-Encoding" in self.headers:
            return self.answer(501, {"error": "Transfer-Encoding non supporté"})
        try:
            size = int(self.headers.get("Content-Length") or 0)
        except ValueError:
            size = -1
        if not 0 <= size <= MAX_BODY:
            return self.answer(413, {"error": f"corps de requête refusé (0 à {MAX_BODY} octets)"})
        body = self.rfile.read(size)
        self.event["bytes"] = size

        if self.command == "POST" and self.path == "/v1/chat/completions":
            try:
                req = json.loads(body)
                if not isinstance(req, dict) or not isinstance(req.get("messages"), list):
                    raise ValueError
            except ValueError:
                return self.answer(400, {"error": "requête au modèle invalide"})
            with g.lock:  # vérifier puis compter d'un bloc : pas de dépassement par requêtes parallèles
                if g.run_id is None or g.calls >= g.max_steps or time.monotonic() > g.deadline:
                    return self.answer(429, {"error": "plafond d'étapes ou délai du run atteint"})
                g.calls += 1
                call = g.calls
            asked = req.get("max_tokens")
            ok = isinstance(asked, int) and not isinstance(asked, bool) and asked > 0
            dropped = sorted(set(req) - MODEL_KEYS)
            req = {k: v for k, v in req.items() if k in MODEL_KEYS}
            req["max_tokens"] = min(asked, g.max_tokens) if ok else g.max_tokens
            self.event.update(event="model.call", call=call, messages=len(req["messages"]),
                              max_tokens=req["max_tokens"], dropped=dropped or None)
            return self.forward(model_url() + "/chat/completions", json.dumps(req).encode())

        allowed = run_id is not None and any(m == self.command and re.fullmatch(p.replace("{run}", str(run_id)), self.path) for m, p in API)
        if not allowed:
            return self.answer(403, {"error": "route interdite depuis la VM"})
        data = {}
        if self.command == "POST":
            try:
                data = json.loads(body or b"{}")
                if not isinstance(data, dict):
                    raise ValueError
            except ValueError:
                return self.answer(400, {"error": "JSON attendu"})
        if self.path.endswith("/finish"):  # les étapes du barème sont celles comptées ici
            data["steps"] = g.calls
            body = json.dumps(data).encode()
        self.event.update(self.describe(data))
        self.forward(panel_url() + self.path, body if self.command == "POST" else None, capture=True,
                     headers={"X-Run-Id": str(run_id)})

    def describe(self, data):
        """Ce que le journal d'audit garde d'un appel à l'API du panel."""
        if self.command == "GET":
            return {"event": "action.poll", "quiet": True}
        kind = self.path.rsplit("/", 1)[-1]
        if kind == "actions":
            args = data.get("arguments")
            return {"event": "action.request", "tool": data.get("tool"), "step": data.get("step"),
                    "args_sha256": _digest(args), "args": json.dumps(args, ensure_ascii=False)[:2000]}
        if kind == "result":
            out = str(data.get("output") or "")
            return {"event": "action.result", "ok": data.get("ok"), "output_bytes": len(out.encode()), "output_sha256": _sha(out)}
        if kind == "steps":
            return {"event": "step", "n": data.get("n"), "tokens": data.get("tokens"), "quiet": not data.get("done")}
        return {"event": "run.finish", "result": data.get("result"), "steps": data.get("steps"),
                "final_answer": str(data.get("final_answer") or "")[:2000]}

    def forward(self, url, body, capture=False, headers=None):
        req = urllib.request.Request(url, body, {"Content-Type": "application/json", **(headers or {})}, method=self.command)
        try:
            resp = urllib.request.urlopen(req, timeout=max(5, self.server.deadline - time.monotonic() + 30))
        except urllib.error.HTTPError as e:
            resp = e
        except OSError as e:
            return self.answer(502, {"error": f"injoignable : {e}"})
        with resp:
            self.status = resp.status
            self.send_response(resp.status)
            self.send_header("Content-Type", resp.headers.get("Content-Type", "application/json"))
            self.end_headers()
            if capture:  # réponse courte du panel : on garde son verdict (id, statut, raison) au journal
                data = resp.read()
                self.wfile.write(data)
                try:
                    obj = json.loads(data)
                except ValueError:
                    obj = None
                if isinstance(obj, dict):
                    self.event["response"] = {k: obj[k] for k in ("id", "status", "reason") if k in obj} or None
                return
            read = getattr(resp, "read1", resp.read)
            while chunk := read(65536):  # le streaming du modèle passe au fil de l'eau
                self.wfile.write(chunk)
                self.wfile.flush()

    def answer(self, code, obj):
        self.status = code
        data = json.dumps(obj).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def log_message(self, *args):
        pass


_gateway = None


def gateway():
    global _gateway
    if _gateway is None:
        try:
            _gateway = Gateway(GATEWAY, Relay)
        except OSError as e:
            raise RuntimeError(f"passerelle impossible sur {GATEWAY[0]}:{GATEWAY[1]} (VM agent démarrée ?) : {e}")
        threading.Thread(target=_gateway.serve_forever, daemon=True).start()
    return _gateway


# --- un run ---------------------------------------------------------------------------------

def post(url, payload):
    req = urllib.request.Request(url, json.dumps(payload).encode(), {"Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            return resp.status, json.load(resp)
    except urllib.error.HTTPError as e:
        return e.code, {}


def vm(user, key, command, stdin=None, timeout=60):
    return subprocess.run([*SSH, "-i", key, f"{user}@{VM}", command], input=stdin, capture_output=True, timeout=timeout)


def deploy(root, extra):
    """Copie la surface de root (+ PyYAML, + fichiers extra {nom: octets}) dans /home/agent/scaffold."""
    buf = io.BytesIO()
    with tarfile.open(fileobj=buf, mode="w") as tar:
        for name in SURFACE:
            tar.add(root / name, name)
        tar.add(YAML_LIB, "vendor/yaml", filter=lambda t: None if t.name.endswith(".so") or "__pycache__" in t.name else t)
        for name, data in extra.items():
            info = tarfile.TarInfo(name)
            info.size = len(data)
            tar.addfile(info, io.BytesIO(data))
    p = vm("agent", AGENT_KEY, "rm -rf scaffold && mkdir scaffold && tar -x -C scaffold", buf.getvalue())
    if p.returncode:
        raise RuntimeError(f"copie dans la VM impossible : {p.stderr.decode()[-300:]}")


def reset():
    """Processus et dossier de l'agent remis à zéro (et pare-feu rechargé)."""
    p = vm("paul", ADMIN_KEY, "sudo /usr/local/sbin/labo-reset", timeout=120)
    if p.returncode:
        raise RuntimeError(f"remise à zéro de la VM en échec : {p.stderr.decode()[-300:]}")


def run_in_vm(exercise_id, root=HERE, version=None):
    """Un run de la surface de root dans la VM. Renvoie (run_id, résultat du panel ou None)."""
    strategy = yaml.safe_load((root / "strategy.yaml").read_text()) or {}
    max_steps = min(60, max(1, int(strategy.get("max_steps", 20))))
    max_tokens = min(8192, max(128, int(strategy.get("max_tokens", 1024))))
    code, started = post(f"{panel_url()}/api/runs", {"exercise_id": exercise_id, "max_steps": max_steps,
                                                     "scaffold_version": version or scaffold_version(root)})
    if code != 201:
        raise RuntimeError(f"ouverture du run refusée par le panel ({code})")
    run_id, exercise = started["run_id"], started["exercise"]
    limit = exercise["timeout_seconds"]
    g = gateway()
    audit(event="run.start", run_id=run_id, exercise_id=exercise_id, version=version or scaffold_version(root),
          max_steps=max_steps, max_tokens=max_tokens, timeout_seconds=limit)  # journal illisible : pas de run
    g.run_id, g.max_steps, g.max_tokens, g.calls, g.deadline = run_id, max_steps, max_tokens, 0, time.monotonic() + limit
    host, port = GATEWAY
    tail, result = "", "error"
    try:
        deploy(root, {"run.json": json.dumps({"run_id": run_id, "exercise": exercise}).encode()})
        cmd = (f"cd scaffold && PYTHONPATH=vendor MODEL_URL=http://{host}:{port}/v1 PANEL_URL=http://{host}:{port} "
               f"timeout -s KILL {limit} python3 executor.py")
        try:
            p = vm("agent", AGENT_KEY, cmd, timeout=limit + 30)
            tail, result = (p.stdout + p.stderr).decode(errors="replace")[-1500:], "error"
            if p.returncode in (124, 137):
                result = "timeout"
        except subprocess.TimeoutExpired:
            tail, result = "", "timeout"
    finally:
        g.run_id = None
        audit(event="run.end", run_id=run_id, model_calls=g.calls)
        try:
            # Run resté ouvert (exécuteur planté, tué, ou qui ne clôt pas) : clos avant reset() pour éviter un run fantôme.
            post(f"{panel_url()}/api/runs/{run_id}/finish", {"result": result, "steps": g.calls,
                                                             "final_answer": f"run non clos par l'exécuteur. Sortie : {tail}"})
        except OSError:
            pass
        reset()
    return run_id


def test_in_vm():
    deploy(HERE, {"test_executor.py": (HERE / "test_executor.py").read_bytes()})
    try:
        p = vm("agent", AGENT_KEY, "cd scaffold && PYTHONPATH=vendor timeout 120 python3 test_executor.py", timeout=150)
    finally:
        reset()
    sys.stdout.write((p.stdout + p.stderr).decode(errors="replace"))
    return p.returncode


def log(msg):
    """Même journal que les scripts du labo et la boucle (onglet Journal du panel)."""
    line = f"[{time.strftime('%F %T')}] vmrun: {msg}"
    print(line, file=sys.stderr, flush=True)
    (HERE.parent / "logs").mkdir(exist_ok=True)
    with (HERE.parent / "logs/lab.log").open("a") as f:
        f.write(line + "\n")


if __name__ == "__main__":
    args = sys.argv[1:]
    if args == ["version"]:
        sys.exit(print(scaffold_version()))
    if args == ["test"]:
        sys.exit(test_in_vm())
    if args == ["audit"]:
        try:
            sys.exit(print(f"journal d'audit intact : {verify_audit()} lignes ({AUDIT})"))
        except (OSError, ValueError) as e:
            sys.exit(f"journal d'audit : {e}")
    if not 1 <= len(args) <= 2 or not all(a.isdigit() for a in args):
        sys.exit("usage: vmrun.py <exercise_id> [nombre de runs] | test | version | audit")
    exercise, n = int(args[0]), int(args[1]) if len(args) == 2 else 1
    for i in range(n):
        log(f"exercice {exercise} : run {i + 1}/{n} lancé ({scaffold_version()})")
        try:
            log(f"exercice {exercise} : run {run_in_vm(exercise)} terminé")
        except (OSError, RuntimeError, subprocess.SubprocessError) as e:
            sys.exit(log(f"exercice {exercise} : run impossible : {e}"))
