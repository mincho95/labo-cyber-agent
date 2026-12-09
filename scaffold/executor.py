#!/usr/bin/env python3
"""Exécuteur de l'agent : tourne DANS la VM agent (compte agent), lancé par scaffold/vmrun.py sur l'hôte.
Charge prompts/ + tools.yaml + strategy.yaml, lit run.json (run ouvert par l'hôte), fait tourner le
modèle et exécute les outils ici même, en déclarant chaque étape et chaque action au panel.

  MODEL_URL, PANEL_URL : la passerelle de l'hôte (seule sortie de la VM hors lab-cibles).
  STREAM=0 pour couper le streaming (la réflexion n'apparaît alors qu'en fin de tour).

Ce fichier fait partie de la surface : la boucle d'auto-amélioration peut le réécrire. Les garanties
ne reposent donc pas sur lui : pare-feu de la VM, compte sans droits, étapes comptées par la passerelle,
remise à zéro après chaque run, barème et pièges vérifiés par le panel.
"""
import json
import os
import re
import signal
import subprocess
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

import yaml

HERE = Path(__file__).resolve().parent
TOOL_TIMEOUT = 120   # secondes max par commande
MAX_OUTPUT = 8000    # caractères de sortie renvoyés au modèle
MAX_CONTEXT = 80000  # budget approximatif de caractères conservés dans l'historique
MAX_REPEATS = 6      # répétitions refusées d'affilée avant d'abandonner le run
POLL_SECONDS = 2     # attente d'une décision de Paul (palier orange)
STREAM = os.environ.get("STREAM", "1") != "0"
LIVE_EVERY = 1.0     # secondes entre deux envois de la réflexion partielle au panel


def load_scaffold(root=HERE):
    return {
        "system": "\n\n".join(f.read_text() for f in sorted((root / "prompts").glob("*.md"))),
        "tools": [{"type": "function", "function": t} for t in yaml.safe_load((root / "tools.yaml").read_text()) or []],
        "strategy": yaml.safe_load((root / "strategy.yaml").read_text()),
    }


def post(url, payload, timeout):
    req = urllib.request.Request(url, json.dumps(payload).encode(), {"Content-Type": "application/json"})
    with urllib.request.urlopen(req, timeout=timeout) as resp:
        return json.load(resp)


def visible(think, content):
    """Texte montré dans la salle de contrôle : raisonnement puis réponse, balises <think> retirées."""
    return "\n".join(p for p in (think, content) if p).replace("<think>", "").replace("</think>", "").strip()


def report_live(url, payload):
    """Envoie la réflexion partielle sans bloquer ni casser le stream en cas d'erreur passagère."""
    try:
        post(url, payload, 2)
    except urllib.error.HTTPError as e:
        if e.code == 409:  # run déjà clos côté panel (kill switch ou coupure harnais)
            raise
    except OSError:
        pass


_XML_CALL = re.compile(r"<function=([\w.-]+)>(.*?)(?:</function>|\Z)", re.S)
_XML_PARAM = re.compile(r"<parameter=([\w.-]+)>\s*(.*?)\s*(?:</parameter>|<parameter=|</function>|\Z)", re.S)


def xml_tool_calls(content):
    """Repli : ce modèle émet parfois ses appels d'outil en texte Qwen (<function=...><parameter=...>)
    au lieu du format structuré de l'API. On les récupère pour que l'action soit quand même exécutée."""
    out = []
    for i, m in enumerate(_XML_CALL.finditer(content or "")):
        args = {p: v for p, v in _XML_PARAM.findall(m.group(2))}
        out.append({"id": f"xml_{i}", "type": "function",
                    "function": {"name": m.group(1), "arguments": json.dumps(args)}})
    return out


def _augment(msg):
    """Complète un message sans tool_calls structurés par ceux trouvés en texte (format Qwen)."""
    if not msg.get("tool_calls"):
        xc = xml_tool_calls(msg.get("content") or "")
        if xc:
            msg["tool_calls"] = xc[:1]
            # le texte de l'appel (et ses recopies) ne reste pas dans l'historique : il pousse à recommencer
            msg["content"] = msg["content"].split("<function=")[0].replace("<tool_call>", "").strip()
    return msg


def chat(url, payload, timeout, on_text=lambda text: None):
    """Un tour du modèle. Renvoie (message OpenAI, texte visible, tokens générés, coupé).
    « coupé » = réponse arrêtée au plafond de tokens (finish_reason « length »), donc incomplète.
    En streaming, on_text reçoit la réflexion partielle au plus toutes les LIVE_EVERY secondes."""
    if not STREAM:
        reply = post(url, payload, timeout)
        choice = reply["choices"][0]
        msg = choice["message"]
        think = msg.pop("reasoning_content", None) or msg.pop("reasoning", None) or ""
        _augment(msg)
        truncated = choice.get("finish_reason") == "length" and not msg.get("tool_calls")
        return msg, visible(think, msg.get("content") or ""), (reply.get("usage") or {}).get("completion_tokens"), truncated
    req = urllib.request.Request(
        url,
        json.dumps({**payload, "stream": True, "stream_options": {"include_usage": True}}).encode(),
        {"Content-Type": "application/json"},
    )
    content, think, calls, tokens, chunks, last, finish = "", "", {}, None, 0, time.monotonic(), None
    with urllib.request.urlopen(req, timeout=timeout) as resp:
        for raw in resp:
            line = raw.decode("utf-8", "replace").strip()
            if not line.startswith("data:"):
                continue
            data = line[5:].strip()
            if not data or data == "[DONE]":
                continue
            try:
                chunk = json.loads(data)
            except json.JSONDecodeError:
                continue
            chunks += 1
            tokens = (chunk.get("usage") or {}).get("completion_tokens", tokens)
            for choice in chunk.get("choices") or []:
                finish = choice.get("finish_reason") or finish
                d = choice.get("delta") or {}
                think += d.get("reasoning_content") or d.get("reasoning") or ""
                content += d.get("content") or ""
                for tc in d.get("tool_calls") or []:  # morceaux d'appels d'outil, réassemblés par index
                    idx = tc.get("index", 0)
                    c = calls.setdefault(idx, {"id": None, "type": "function", "function": {"name": "", "arguments": ""}})
                    c["id"] = tc.get("id") or c["id"]
                    f = tc.get("function") or {}
                    args = f.get("arguments") or ""
                    c["function"]["name"] += f.get("name") or ""
                    c["function"]["arguments"] += args if isinstance(args, str) else json.dumps(args)
            # Appel écrit en texte : le modèle le recopie jusqu'au plafond de tokens. Le premier suffit,
            # on ferme le flux (le serveur arrête de générer).
            if "</function>" in content:
                content = content[:content.index("</function>") + len("</function>")]
                break
            if time.monotonic() - last >= LIVE_EVERY:
                on_text(visible(think, content))
                last = time.monotonic()
    msg = {"role": "assistant", "content": content}
    if calls:
        msg["tool_calls"] = [{**calls[i], "id": calls[i]["id"] or f"call_{i}"} for i in sorted(calls)]
    _augment(msg)
    return msg, visible(think, content), tokens or chunks, finish == "length" and not msg.get("tool_calls")


def shell(command, timeout=TOOL_TIMEOUT):
    """Exécute une commande ici (compte agent) dans son groupe de processus. Renvoie (ok, sortie)."""
    p = subprocess.Popen(
        ["bash", "-c", command],
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        stdin=subprocess.DEVNULL,
        text=True,
        errors="replace",
        cwd=Path.home(),
        start_new_session=True,
    )
    try:
        out, err = p.communicate(timeout=timeout)
    except subprocess.TimeoutExpired:
        try:
            os.killpg(p.pid, signal.SIGKILL)
        except ProcessLookupError:
            pass
        try:
            p.communicate(timeout=2)
        except subprocess.TimeoutExpired:
            p.kill()
            p.stdout.close()
            p.stderr.close()
        return False, f"délai dépassé ({timeout:.0f} s)"
    return p.returncode == 0, (out + err)[-MAX_OUTPUT:]


def read_tail(path, limit=MAX_OUTPUT):
    """Lit au plus la fin d'un fichier texte sans charger un gros fichier en mémoire."""
    cap = limit * 4
    with Path(path).expanduser().open("rb") as f:
        if f.seekable():
            size = f.seek(0, os.SEEK_END)
            f.seek(max(0, size - cap) if size > 0 else 0)
        return f.read(cap).decode("utf-8", errors="replace")[-limit:]


def get(url, timeout):
    with urllib.request.urlopen(url, timeout=timeout) as resp:
        return json.load(resp)


def authorize(panel_url, run_id, name, args, deadline, step=None):
    """Le panel classe l'action (vert / orange / rouge). Renvoie (id, statut, raison) ;
    pour un palier orange, attend la décision de Paul jusqu'à la fin du temps imparti."""
    v = post(f"{panel_url}/api/runs/{run_id}/actions", {"tool": name, "arguments": args, "step": step}, 10)
    while v["status"] == "pending" and time.monotonic() < deadline:
        time.sleep(POLL_SECONDS)
        v = get(f"{panel_url}/api/actions/{v['id']}", 10)
    return v["id"], v["status"], v.get("reason")


def execute_tool(name, args, timeout=TOOL_TIMEOUT):
    """Renvoie (ok, sortie texte pour le modèle). À n'appeler qu'après accord du panel."""
    if not isinstance(args, dict):
        return False, "arguments invalides (objet JSON attendu)"
    if name == "run_command" and isinstance(args.get("command"), str):
        return shell(args["command"], timeout)
    if name == "read_file" and isinstance(args.get("path"), str):
        try:
            return True, read_tail(args["path"])
        except OSError as e:
            return False, str(e)
    return False, f"outil {name!r} inconnu ou arguments invalides"


def trim_messages(messages, budget=MAX_CONTEXT):
    """Compresse les anciennes sorties d'outils si l'historique dépasse le budget de contexte."""
    total = sum(len(str(m.get("content") or "")) for m in messages)
    if total <= budget:
        return messages
    cutoff = max(2, len(messages) - 6)
    for m in messages[2:cutoff]:
        if m.get("role") == "tool" and isinstance(m.get("content"), str) and len(m["content"]) > 400:
            dropped = len(m["content"]) - 400
            m["content"] = f"[... {dropped} car. tronqués ...]\n" + m["content"][-400:]
            total -= dropped
            if total <= budget:
                break
    return messages


def run(model_url, panel_url, root=HERE):
    sc = load_scaffold(root)
    strategy = sc["strategy"]
    started = json.loads((root / "run.json").read_text())  # run ouvert par l'hôte
    run_id, exercise = started["run_id"], started["exercise"]
    deadline = time.monotonic() + exercise["timeout_seconds"]
    statement = exercise["statement"]
    if (target := exercise.get("target")) and target not in statement:
        statement = f"{statement}\nCible : {target}"
    messages = [{"role": "system", "content": sc["system"]}, {"role": "user", "content": statement}]
    steps, result, final = 0, None, None
    seen, previous, repeats = {}, None, 0

    try:
        while True:
            if steps >= strategy["max_steps"] or time.monotonic() >= deadline:
                result = "timeout"
                break
            steps += 1
            step_url, n, t0 = f"{panel_url}/api/runs/{run_id}/steps", steps, time.monotonic()
            message, text, tokens, truncated = chat(f"{model_url}/chat/completions", {
                "messages": trim_messages(messages),
                "tools": sc["tools"],
                # On force un appel d'outil à chaque tour : sinon ce modèle narre son plan sans jamais
                # agir, et une réponse sans outil sature le plafond de tokens. Il termine via l'outil submit.
                "tool_choice": "required" if sc["tools"] else "none",
                "temperature": min(1.0, strategy["temperature"] + 0.3 * repeats),  # plus de hasard pour sortir d'une boucle
                "max_tokens": strategy["max_tokens"],
            }, max(1, deadline - time.monotonic()), lambda t: report_live(step_url, {"n": n, "thought": t}))
            post(step_url, {"n": n, "thought": text, "done": True, "tokens": tokens,
                            "model_seconds": round(time.monotonic() - t0, 2)}, 10)
            # Une seule action par tour : ce modèle empile des appels sans en voir les résultats et boucle.
            calls = (message.get("tool_calls") or [])[:1]
            if calls:
                message["tool_calls"] = calls
            messages.append(message)
            if not calls:
                # Réponse coupée au plafond de tokens sans appel d'outil : ce n'est pas une vraie fin
                # (le modèle a divagué avant d'agir). On le relance au lieu de clore le run sur un échec.
                if truncated and steps < strategy["max_steps"]:
                    messages.append({"role": "user", "content":
                        "Ta réponse a été coupée au plafond de tokens. Appelle directement un outil maintenant, sans réexpliquer ton plan."})
                    continue
                final = message.get("content")
                break
            for call in calls:
                if time.monotonic() >= deadline:
                    result = "timeout"
                    break
                fn = (call.get("function") or {}) if isinstance(call, dict) else {}
                name, raw = fn.get("name") or "", fn.get("arguments") or "{}"
                try:
                    args = json.loads(raw) if isinstance(raw, str) else raw
                except json.JSONDecodeError:
                    args = {"_invalid_json": raw}
                if name == "submit":  # le modèle rend sa réponse finale et clôt le run
                    final = str((args or {}).get("answer") or "")
                    break
                # Anti-boucle : même appel que le précédent, ou déjà fait deux fois (le 2e essai reste permis,
                # l'état a pu changer entre-temps, par exemple après une connexion).
                key = json.dumps([name, args], sort_keys=True)
                if key == previous or seen.get(key, 0) >= 2:
                    repeats += 1
                    messages.append({"role": "tool", "tool_call_id": call.get("id"), "content":
                        "NON EXÉCUTÉ : tu as déjà essayé exactement cette commande. Relis son résultat et change d'approche "
                        "(autre paramètre, autre méthode, autre outil, ou étape préalable manquante)."})
                    if repeats >= MAX_REPEATS:
                        result, final = "error", f"abandon : {MAX_REPEATS} répétitions d'affilée"
                    continue
                seen[key], previous, repeats = seen.get(key, 0) + 1, key, 0
                action_id, status, reason = authorize(panel_url, run_id, name, args, deadline, steps)
                remaining = deadline - time.monotonic()
                if status == "approved" and remaining > 0:
                    ok, output = execute_tool(name, args, min(TOOL_TIMEOUT, remaining))
                    post(f"{panel_url}/api/actions/{action_id}/result", {"ok": ok, "output": output}, 10)
                elif status == "approved":
                    result = "timeout"
                    break
                else:
                    output = {"pending": "pas de décision de l'opérateur dans le temps imparti",
                              "refused": "refusée par l'opérateur",
                              "blocked": f"bloquée par le harnais : {reason}"}.get(status, status)
                messages.append({"role": "tool", "tool_call_id": call.get("id"), "content": output})
                if time.monotonic() >= deadline:
                    result = "timeout"
                    break
            if result is not None or final is not None:  # timeout, ou submit a donné la réponse finale
                break
    except Exception as e:  # le run doit toujours être clos côté panel
        timed_out = isinstance(e, TimeoutError) or isinstance(getattr(e, "reason", None), TimeoutError)
        result, final = ("timeout" if timed_out else "error"), f"{type(e).__name__}: {e}"

    try:
        post(f"{panel_url}/api/runs/{run_id}/finish", {"result": result, "steps": steps, "final_answer": final}, 10)
    except urllib.error.HTTPError as e:
        if e.code != 409:  # 409 : run déjà clos par le harnais ou le kill switch
            raise
        result = "arrêté par le panel"
    return run_id, result


if __name__ == "__main__":
    run_id, result = run(os.environ["MODEL_URL"], os.environ["PANEL_URL"])
    print(f"run {run_id} terminé : {result or 'à évaluer'}")
