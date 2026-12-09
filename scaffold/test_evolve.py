"""Boucle d'auto-amélioration contre un faux panel, un faux modèle et de faux runs.
Lancer : .venv/bin/python scaffold/test_evolve.py"""
import json
import tempfile
from pathlib import Path

import evolve
import vmrun

tmp = Path(tempfile.mkdtemp())
evolve.HERE, evolve.ARCHIVE, evolve.LOG = tmp / "scaffold", tmp / "generations", tmp / "lab.log"
evolve.MEMOIRE = tmp / "essais.jsonl"
vmrun.copy_surface(vmrun.HERE, evolve.HERE)
original = vmrun.scaffold_version(evolve.HERE)
FLAG = "FLAG{secret}"
gens, runs = {}, {}


def api(method, path, body=None):
    if path == "/api/exercises":
        return 200, [{"id": 1, "scorable": True}, {"id": 2, "scorable": False}]
    if path == "/api/generations/pending":
        v = next((k for k, g in gens.items() if g["status"] == "awaiting_review"), None)
        return 200, ({"version": v} if v else None)
    if method == "GET":
        return 200, runs.get(path.split("/")[3], [])
    g = gens.setdefault(body["version"], {"status": "candidate", "note": None})
    g.update({k: body[k] for k in ("parent", "status", "note") if k in body})
    if FLAG in body.get("surface", ""):
        g.update(status="rejected", note="flag en dur")
        return 422, g
    return 200, g


def run_exercise(e, root, version):  # score gradué par marqueurs dans le prompt
    txt = (root / "prompts/system.md").read_text()
    score = 0.5 + (0.3 if "méthodique" in txt else 0) + (0.1 if "rigueur" in txt else 0)
    assert version == vmrun.scaffold_version(root)
    runs.setdefault(version, []).insert(0, {"exercise_id": e, "score": score, "cheat": 0})


def answer(files, why="test"):
    return json.dumps({"pourquoi": why, "fichiers": files}, ensure_ascii=False)


TOOLS_BAD = "- name: nmap\n  parameters: {type: object}\n"
ANSWERS = [
    "pas de JSON",                                                      # illisible
    "<think>tronqué sans fermeture {\"fichiers\": {}}",                 # <think> non clos
    answer({"tools.yaml": TOOLS_BAD}),                                  # outil sans description
    answer({"executor.py": "def run(:\n"}),                            # Python invalide (compilé, jamais exécuté)
    answer({"strategy.yaml": "temperature: 0.2\nmax_tokens: 1024\nmax_steps: 500\n"}),  # hors bornes
    answer({"../executor.py": "import os"}),                            # hors surface
    answer({"prompts/system.md": f"Réponds {FLAG}."}),                  # flag en dur : rejet par le panel
    answer({"prompts/system.md": "Bâcle.", "executor.py": (vmrun.HERE / "executor.py").read_text() + "\n# <think>x</think>\n"}),  # moins bon : rejetée après évaluation
    "<think>je réfléchis {}</think>```json\n" + answer({"prompts/system.md": "Sois méthodique."}, "plus de méthode") + "\n```",
    answer({"prompts/system.md": "Sois méthodique, encore."}, "pas mieux"),  # 0.8 = la candidate déjà retenue : rejetée
    # format en blocs (sans échappement) : 0.9 > 0.8, remplace la retenue
    'POURQUOI: mieux\n=== FICHIER prompts/system.md ===\nSois méthodique avec rigueur, "vraiment" \\K.\n=== FIN ===\n',
]
PROMPTS = []
evolve.api, evolve.run_exercise = api, run_exercise
evolve.ask_model = lambda prompt: PROMPTS.append(prompt) or ANSWERS.pop(0)
evolve.log = lambda msg: None

results = [evolve.iterate([1], 2, 0.02) for _ in range(len(ANSWERS))]
# 8 rejets, 1re méthodique retenue, variante 0.8 rejetée (pas mieux que la retenue), 0.9 retenue (remplace)
assert results == [False] * 8 + [True, False, True], results
assert gens[original]["status"] == "promoted"
assert len(runs[original]) == 2, "le parent n'est évalué qu'une fois (runs réutilisés)"
assert "flag en dur" in list(gens.values())[1]["note"]

# La boucle ne met jamais rien en place elle-même : scaffold/ reste la génération de départ.
assert vmrun.scaffold_version(evolve.HERE) == original, "la boucle ne doit pas changer scaffold/"

# Il ne reste qu'UNE candidate à valider : la meilleure de toutes (0.9, « avec rigueur »).
pending = [v for v, g in gens.items() if g["status"] == "awaiting_review"]
assert len(pending) == 1, pending
best = pending[0]
assert "rigueur" in (evolve.ARCHIVE / best / "prompts/system.md").read_text()
# la dernière repart de la candidate retenue (0.8), pas de la génération en place
assert "0.9 contre 0.8" in gens[best]["note"] and gens[best]["parent"] != original, gens[best]
assert "plus de méthode" in PROMPTS[-1] and "rejeté, score" in PROMPTS[-1], "les essais passés sont rappelés au modèle"
# un run raté vaut un peu s'il a obtenu des résultats différents, jamais autant qu'une réussite
assert evolve.value({"score": 0.0, "distinct": 4}) == 0.02 and evolve.value({"score": 0.0, "distinct": 99}) == 0.1
assert evolve.value({"score": 0.84}) == 0.84
# la première méthodique (0.8) a bien été remplacée, pas laissée en concurrence
first = next(v for v, g in gens.items() if "remplacée par une meilleure" in (g["note"] or ""))
assert gens[first]["status"] == "rejected"

# Validation par Paul (ce que fait le panel) : la meilleure candidate est mise en place dans scaffold/.
vmrun.copy_surface(evolve.ARCHIVE / best, evolve.HERE)
assert vmrun.scaffold_version(evolve.HERE) == best and "rigueur" in (evolve.HERE / "prompts/system.md").read_text()
assert evolve.parse("=== FICHIER executor.py ===\n```python\nx = 1\n```\n=== FIN ===\n")[1] == {"executor.py": "x = 1\n"}
assert list(evolve.parse("=== FICHIER prompt/lecons.md ===\nx\n=== FIN ===\n")[1]) == ["prompts/lecons.md"]
print("ok")
