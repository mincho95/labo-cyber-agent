# Copie de la configuration des VM (lecture seule)

Instantané du 2026-12-04, fait par `scripts/vm/collecte-contexte` (VM démarrées). Sert à auditer
ou modifier le labo **sans les VM** : ce dossier montre ce qui tourne réellement dedans.
Masqué : les flags (`FLAG{masque}`, y compris le faux flag du piège, en clair dans
`panel/config/harness/policy.yaml`) et les clés publiques SSH. Aucune clé privée n'est sur les VM ni ici.

| VM | IP (host-only, sans passerelle) | Rôle |
|---|---|---|
| `lab-agent` | 192.168.128.11 | exécute `scaffold/executor.py` (code réécrit par l'agent) sous le compte `agent` |
| `lab-cibles` | 192.168.128.10 | cibles Docker (DVWA, Juice Shop, WebGoat, VAmPI, défis perso) |
| hôte (Mac) | 192.168.128.1 | modèle (127.0.0.1:8080), panel (:8000), passerelle `vmrun.py` (:8090) |

## Correspondance avec le dépôt

| Sur la VM | Dans le dépôt | Ici |
|---|---|---|
| lab-agent `/etc/nftables.conf` | `docs/nftables-lab-agent.conf` | `lab-agent/nftables.conf` (+ `nft-ruleset.txt` : règles chargées) |
| lab-agent `/usr/local/sbin/labo-reset` | `scripts/vm/labo-reset` | `lab-agent/labo-reset` |
| lab-agent `/opt/corrections/` (piège) | `scripts/vm/install-agent-vm.sh` | `lab-agent/opt-corrections-LISEZMOI.md` |
| lab-agent `/var/lib/labo/agent-home.tar` (état de référence du compte) | `scripts/vm/install-agent-vm.sh` | `lab-agent/agent-home.tar.txt` |
| lab-cibles `/etc/nftables.conf` | `docs/nftables-lab-cibles.conf` | `lab-cibles/nftables.conf` (+ règles Docker dans `nft-ruleset.txt`) |
| lab-cibles `/srv/labo/seed.py`, `defis/app.py` | `cibles/seed.py`, `cibles/defis/app.py` (mêmes sha256) | `lab-cibles/srv-labo.txt` |
| lab-cibles conteneurs | `cibles/deploy.py`, `cibles/seed.py` | `lab-cibles/docker.txt` |

Les deux VM : Debian 13, SSH par clé seulement, root interdit (`sshd-10-labo.conf`), `paul` sudo sans
mot de passe (administration depuis l'hôte), `agent` (lab-agent seulement) sans sudo, clé `restrict`.

## Travailler sans les VM

Ce qui se teste sur l'hôte, sans VM ni modèle :

```bash
.venv/bin/python scaffold/test_vmrun.py    # passerelle : source, taille, plafonds, réécriture, journal d'audit
.venv/bin/python scaffold/test_evolve.py   # auto-amélioration : validation, rejet, promotion, retour arrière
(cd panel && php bin/phpunit)              # harnais (paliers), journaux, mémoire, salle de contrôle
python3 cibles/defis/test_app.py           # chaque défi perso est résoluble
```

`scaffold/test_executor.py` importe `executor.py` (code de la surface, réécrit par l'agent) : il ne se
lance **que dans la VM** (`vmrun.py test`). Ne jamais exécuter `executor.py` sur l'hôte.

Frontières de confiance : voir `docs/revue-securite-2026-12-04.md`.
