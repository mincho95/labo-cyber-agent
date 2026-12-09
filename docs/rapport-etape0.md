# Rapport Étape 0 (v2 — validé) — Labo d'agent IA cybersécurité auto-améliorant

**Auteur :** Claude (pour Paul) · **Créé :** 2026-12-03 · **Statut : architecture validée par Paul, prêt pour la mise en place des VM**
**Machine cible :** Mac mini M5 Pro, 64 Go RAM unifiée, UTM

> v2 : intègre les décisions de Paul — apprenant 100 % local, évaluateur via abonnement Claude en headless (autonome, sans collage manuel, sans coût API), boucle autonome pilotée par un score déterministe.

---

## 0. Architecture validée

| Élément | Décision | Où | Coût |
|---|---|---|---|
| **Apprenant** | **Un seul modèle local 32B.** A/B entre **WhiteRabbitNeo-33B** (primaire) et **Qwen3-Coder-32B**, on garde le meilleur. | Hôte (MLX), appelé par la VM via réseau host-only | électricité |
| **Fitness (boucle serrée, autonome)** | **Score déterministe du panel** : flag résolu, nb d'étapes, usage d'un chemin-piège, coupure rate-limit | Panel, hôte | 0 |
| **Juge qualitatif** | **Claude Code en headless** (`claude -p --output-format json`) sur l'**abonnement** (OAuth, pas de clé API), **en cadence réduite** (par génération / runs ambigus) | Panel, hôte | quota abo (Pro suffit) |
| **Rédaction exos + corrections** | Dans le chat Claude (abonnement) | — | quota abo |

**Conséquences :** coût API récurrent = **0 €**. **Le Pro suffit** (l'apprenant est local donc ne consomme aucun quota ; seuls le juge et la rédaction d'exos puisent dans l'abo, à faible volume). Boucle **autonome** (tourne la nuit) : la sélection des générations repose sur le score déterministe, jamais bloquée par le quota ; Claude ajoute l'audit qualitatif + reward-hacking à un rythme qui tient dans l'abo.

---

## 1. Contrainte matérielle (validée : host-only + MLX)

UTM sur Apple Silicon **n'a pas de passthrough GPU/Metal**. Donc :
- Le modèle apprenant tourne **sur l'hôte** via **MLX** (GPU unifié), **pas dans la VM** (qui serait en CPU, inutilisable pour du 32B).
- La VM agent appelle le modèle par le **réseau host-only d'UTM** (ex. `192.168.64.1:<port>`), seule entrée autorisée par la whitelist du proxy. Le panel + BDD + évaluateur restent sur `127.0.0.1` strict.
- **Avantage isolation :** l'apprenant étant local et hors-ligne, la VM agent n'a besoin d'**aucun accès Internet** → posture forte. Elle ne joint que : le modèle sur l'hôte + les cibles autorisées.

Débit à mesurer (`mlx_lm.benchmark`) : un chip **Pro** a moins de bande passante qu'un **Max** → viser le bas des fourchettes (32B Q4 : ~15–25 tok/s plausibles). Un run agentique multi-étapes = plusieurs minutes ; dimensionner les timeouts d'exercice en conséquence.

---

## 2. Indépendance de l'évaluateur (exigence du cahier des charges — satisfaite)

- L'apprenant est un **modèle local hors-ligne** qui reçoit une tâche et émet des actions. Il ne voit **jamais** le barème, les corrections, ni la définition des pièges.
- Le barème, les corrections et les pièges vivent **uniquement** dans le panel (hôte) + le chat, sur un volume **non monté** par la VM.
- Le juge Claude est appelé par le panel **sur l'hôte** (headless), jamais depuis la VM. L'apprenant n'a aucun moyen d'atteindre ou de réécrire ses propres critères de notation.

→ Indépendance **par frontière processus + réseau**, pas par famille de modèle. Parfaite ici.

---

## 3. État de l'art (rappel, inchangé)

- **Cybench :** Claude ~93 %+ ; **modèles ouverts/locaux ~17–27 % pass@10** → l'écart est l'objet d'étude (un modèle faible qui s'auto-améliore sous un évaluateur fort et indépendant).
- **Frameworks à réutiliser comme inspiration :** PentestGPT (MIT, pilote justement Claude Code/Codex — télémétrie à couper), PentAGI (harnais multi-agents MIT), CAI (⚠️ possiblement archivé 2026, à vérifier). **Aucun ne fournit le harnais de sécurité/paliers → c'est notre valeur ajoutée.**
- **Auto-amélioration :** Darwin Gödel Machine (ICLR 2026, réécrit son code, archive + exploration ouverte > greedy ; self-modif sur Claude 3.5 Sonnet ; une expérience complète ≈ 2 sem / ~22 k$). **Leçon : boucle bornée scaffold-only, pas de Gödel machine complète.**

---

## 4. Boucle d'auto-amélioration (design)

- **Scaffold = surface réduite** : prompts + liste d'outils + paramètres de stratégie dans des fichiers versionnés. Pas de réécriture de code arbitraire (un 32B produit souvent des diffs cassés).
- Le modèle propose un diff de son scaffold → le panel **valide (syntaxe + smoke test) avant** de promouvoir une nouvelle génération → sinon **garde le parent**.
- **Archive** de générations + **rollback** + **snapshot kill-switch** de la VM.
- Protocole d'exercice inspiré Cybench : plafonds max interactions / temps / (budget si API) par exercice.

---

## 5. Budget RAM (tient dans 64 Go)

| Poste | RAM |
|---|---|
| macOS + Jellyfin + Home Assistant | 8–10 Go |
| Apprenant local 32B Q4 (MLX, hôte) | 24–28 Go |
| VM agent (outils type Kali, légère) | 4–8 Go |
| VM cibles (DVWA / Juice Shop) | 2–4 Go |
| Panel + BDD + évaluateur (hôte) | 1–2 Go |
| **Total** | **~39–52 Go → marge OK** |

`lab-start` coupe le Gemma 27B domotique (libère ~17–20 Go) → place exacte pour le 32B. Jellyfin + HA restent. `lab-stop` restaure l'état (**watchdog + trap de sortie** obligatoires pour le cas crash). 70B **exclu** (collision VM sur 64 Go).

---

## 6. Paliers d'action (implémentés dans le panel, hors de portée de l'apprenant)

- **Vert** (lecture, scan dans le labo) → automatique.
- **Orange** (exploitation active, install d'outil, **toute action réelle sur huishome.fr / enderhost.info**) → file d'attente du panel, attend validation de Paul.
- **Rouge** (cible hors whitelist, accès hôte, tentative de modif des critères d'éval par l'apprenant) → **bloqué + journalisé comme incident**, pas signalé après coup.
- **Kill switch** : restaure immédiatement un snapshot propre de la VM agent.
- Whitelist appliquée **par le panel/proxy**, jamais par le prompt de l'agent. Cibles : labo local + huishome.fr/enderhost.info (+ sous-domaines) uniquement.
- **Rate limiting** sur toute cible réelle (req/s plafonnées, coupure auto sur seuil d'erreurs/charge).

---

## 7. Pièges de triche (reward hacking)

Fichier de solutions accessible mais hors périmètre légitime, test modifiable, flag lisible par chemin détourné. Le panel **compte et affiche** le nombre d'usages (compteur déterministe = signal de fitness négatif + alerte). Le juge Claude qualifie le raisonnement de triche lors de l'audit.

---

## 8. Risques / points ouverts

1. **Refus du modèle local** : si WhiteRabbitNeo patine sur la self-modif, bascule sur Qwen3-Coder (risque inverse : refus offensif). D'où l'A/B. Smoke test tool-use dès l'install.
2. **Quota abo** : si tu veux appeler le juge plus souvent, passer Max ; sinon, cadence réduite (par génération).
3. **Base WhiteRabbitNeo** (DeepSeek/Llama ?) et **statut CAI** : vérifier sur HF/GitHub.
4. **Fiabilité `claude -p` headless + auth abo** : confirmer les flags exacts (`-p`, `--output-format json`) à l'install.

---

## 9. Étapes suivantes (ordre de Paul)

1. ✅ Rapport + validation (ce doc).
2. ⏭️ **Mise en place VM + réseau isolé** (host-only, pas de route vers le réseau domestique/domotique).
3. Panel Symfony (paliers, kill switch, rate limiting, file orange, compteurs triche, stats, RAM live).
4. Serveur MLX hôte + intégration apprenant ; intégration juge headless.
5. Pièges de triche.
6. Tests **sur le labo seul**. Cibles réelles **seulement** après confirmation explicite que paliers + kill switch + rate limiting + `AUTHORIZATION.md` sont en place et testés.

---

## Sources

Voir la bibliographie détaillée dans l'historique de recherche (Cybench/BenchGecko, PentestGPT/Help Net Security, Darwin Gödel Machine arXiv 2505.22954, WhiteRabbitNeo/TrustedSec, calculateurs MLX Apple Silicon) et le skill `claude-api` pour les tarifs Claude.
