# Revue d'architecture et de sécurité défensive de l'agent (2026-12-04)

Périmètre : les mécanismes de contrôle de l'agent (confinement, validation, boucles, journalisation).
Pas les cibles. Statut des lots en bas.

## Frontières de confiance

```
modèle (hôte) ◄── passerelle vmrun.py :8090 (fiable) ◄── executor.py (VM, NON fiable) ──► cibles
                        │                                  │
                        └────► panel /api ◄────────────────┘  (paliers + ActionLog : déclarés par la VM)
```

- **Fiable (hôte)** : `scaffold/vmrun.py`, `scaffold/evolve.py`, le panel, les scripts.
- **Non fiable** : la surface `scaffold/{prompts/,tools.yaml,strategy.yaml,executor.py}`, réécrite par l'agent.
- **Vrai confinement** : pare-feu nftables de lab-agent (sortie vers lab-cibles et passerelle seulement),
  compte `agent` sans droits, remise à zéro après chaque run, instantanés + kill switch.

Points solides : une action en attente sans décision n'est pas exécutée ; `finish` n'accepte que
`null|timeout|error` ; étapes comptées par la passerelle ; propositions validées sans exécution
(`compile()`), chemins filtrés ; flag en dur rejeté ; lab-cibles ne joint pas l'hôte ; API en JSON seul (pas de CSRF).

## 1. Garde-fous et sandboxing

| # | Gravité | Constat | Où | Correction |
|---|---|---|---|---|
| 1.1 | Critique | Paliers, file de validation et `ActionLog` dépendent de l'exécuteur, réécrivable : il peut sauter `authorize()`, ou faire valider A et exécuter B | `scaffold/executor.py` | Runner de confiance dans la VM (compte `runner`, root-owned, socket unix) qui demande l'accord, n'exécute que le hachage validé, journalise ; nftables `meta skuid` : seul `runner` joint les cibles |
| 1.2 | Élevé | Harnais = liste noire de regex sur le texte, contournable par indirection ; noms de domaine nus non repérés | `panel/src/Service/Harness.php` | Signal d'alerte, pas une frontière ; frontière réseau (1.1, 1.6) |
| 1.3 | Moyen | Passerelle sans contrôle de l'IP source | `scaffold/vmrun.py` | **Fait** (lot 1) |
| 1.4 | Moyen | Corps de requête lu sans plafond (mémoire hôte, longueur négative) | `scaffold/vmrun.py` | **Fait** (lot 1) |
| 1.5 | Moyen | Requête au modèle relayée telle quelle (`max_tokens`, `n`, `model`) | `scaffold/vmrun.py` | **Fait** (lot 1) |
| 1.6 | À prévoir | Cibles réelles = ouvrir la VM vers Internet, donc perdre le confinement | `docs/nftables-lab-agent.conf` | Proxy de sortie sur l'hôte (liste blanche de domaines, débit, validation) |
| 1.7 | Faible | `GET/POST /api/actions/{id}` non rattachés au run en cours | `scaffold/vmrun.py` | En-tête `X-Run-Id` ajouté par la passerelle, vérifié par le panel |

## 2. Erreurs, boucles, tokens

| # | Gravité | Constat | Où | Correction |
|---|---|---|---|---|
| 2.1 | Élevé | Contexte sans plafond (sorties d'outil jusqu'à 8 000 car. à chaque tour) : dépassement de contexte, coût quadratique | `executor.py` | Budget de contexte (anciennes sorties tronquées) ; corps plafonné à la passerelle (fait) |
| 2.2 | Élevé | Pas de plafond d'appels d'outil par réponse du modèle | `executor.py` | `max_actions_per_step` dans `policy.yaml`, appliqué par le panel |
| 2.3 | Moyen | Une boucle de commandes qui réussissent n'est jamais coupée (seuls 15 échecs coupent) | `ApiController::cutIfFailing` | `max_identical_actions` (même hachage d'arguments) |
| 2.4 | Moyen | `shell()` : enfants orphelins après délai, sortie entière en mémoire ; `read_file` lit tout le fichier | `executor.py` | `start_new_session` + `killpg`, lectures bornées (dans le runner, puisque l'exécuteur est réécrit) |
| 2.5 | Faible | Compteur de la passerelle non atomique | `vmrun.py` | **Fait** (lot 1) |
| 2.6 | Moyen | Prompt « tu DOIS appeler un outil » + `max_steps` 40 + `max_tokens` 2048 : pire cas ×4 | `scaffold/prompts/system.md` | Budget de tokens par run à la passerelle |
| 2.7 | Faible | L'attente d'une décision humaine consomme le délai du run | `executor.py` | Suspendre ou prolonger le délai pendant une attente |
| 2.8 | Élevé | Sorties des cibles dans le compte rendu → `MUTATE` réécrit `executor.py` → promu sans relecture | `evolve.py` | Compte rendu balisé comme données ; relecture humaine du diff pour toute promotion qui change `executor.py` |
| 2.9 | Faible | Code de l'agent dans le même dossier (`sys.path`) que le code de confiance | `scaffold/` | Surface dans `scaffold/surface/` |

## 3. Traçabilité et validation humaine

Seul du code de confiance écrit le journal d'audit :

| Source | Fiable | Contenu |
|---|---|---|
| Passerelle | oui | chaque requête VM → hôte (**fait** : `var/audit/gateway.jsonl`, `vmrun.py audit`) |
| Runner (1.1) | oui | chaque action réellement exécutée |
| Panel | oui | classement, décision humaine, clôture, promotion |
| `executor.py` | non | réflexion (`Step`) : lecture seule |
| auditd de la VM, récupéré avant `labo-reset` | oui | `execve` du compte `agent` ; écart avec les actions déclarées = alerte |

Schéma d'événement (JSONL chaîné) : `ts, seq, prev, run_id, generation, step, actor, event, tool,
args_sha256, args, tier, rule, decision, decided_by, decided_at, exit_code, duration_ms, output_bytes, output_sha256, tokens`.

Machine à états : `requested → classified → {vert: auto | orange: pending → approved/refused/expired | rouge: blocked} → executed → result`,
exécution seulement si `args_sha256` = hachage validé.

Manques : lien validation ↔ hachage ; `decided_by`/`decided_at` sur `ActionLog` ; mode `default_tier: orange` ;
promotion en `awaiting_review` quand `executor.py` change ; décisions acceptées depuis l'hôte seul quand des
cibles réelles sont actives ; la purge 7 jours vide aussi les sorties des incidents (`Logs::purge` : exclure
`tier = 'rouge' OR cheat = 1` et les décisions humaines).

## Lots

1. **Fait** — passerelle : IP source, taille de corps, verrou, réécriture de la requête au modèle, journal d'audit chaîné (`scaffold/test_vmrun.py`).
2. Panel : 2.2, 2.3, `decided_by/at`, `default_tier`, incidents gardés à la purge.
3. Relecture humaine des promotions qui changent `executor.py` (2.8).
4. Avant toute cible réelle : runner de confiance + `meta skuid`, proxy de sortie (1.1, 1.6).
