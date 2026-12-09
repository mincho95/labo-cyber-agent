#!/bin/bash
# Installe les outils offensifs dans lab-agent (compte root), lancés ensuite par l'agent via run_command.
# Les paquets sont dans l'image de la VM : ils survivent à labo-reset (qui ne remet à zéro que /home/agent).
#
# PRÉREQUIS : la VM doit avoir un accès Internet TEMPORAIRE le temps de l'install, puis être réisolée.
# Depuis l'hôte, host-only (192.168.128.0/24), Internet coupé par défaut :
#   1. NAT temporaire sur l'hôte :
#      echo 'nat on en0 from 192.168.128.0/24 to any -> (en0)' | sudo pfctl -a 'com.apple.internet-sharing/shared_v4' -f -
#   2. Côté VM : route + DNS + firewall ouvert :
#      ssh paul@192.168.128.11 'sudo ip route replace default via 192.168.128.1; echo nameserver 8.8.8.8 | sudo tee /etc/resolv.conf; sudo nft flush ruleset'
#   3. Lancer ce script :
#      ssh paul@192.168.128.11 sudo bash -s < scripts/vm/install-agent-tools.sh
#   4. RÉISOLER (indispensable) :
#      ssh paul@192.168.128.11 'sudo ip route del default via 192.168.128.1; echo -n | sudo tee /etc/resolv.conf; sudo nft -f /etc/nftables.conf'
#      sudo pfctl -a 'com.apple.internet-sharing/shared_v4' -F nat
#   5. Vérifier : depuis la VM, ping 8.8.8.8 doit échouer, 192.168.128.10:8080 doit répondre.
set -eu

apt-get update -qq
# nikto absent de Trixie ; installé par git plus bas. Tout le reste est dans Trixie.
DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
  nmap sqlmap hydra gobuster ffuf whatweb wfuzz dirb netcat-openbsd curl git python3-pip \
  libxml-writer-perl libnet-ssleay-perl

# nikto (Perl) depuis git
rm -rf /opt/nikto
git clone --depth 1 https://github.com/sullo/nikto /opt/nikto
ln -sf /opt/nikto/program/nikto.pl /usr/local/bin/nikto

# wordlists : common de SecLists + les listes de dirb (big.txt sert de liste « medium »)
install -d /usr/share/wordlists
wget -q -O /usr/share/wordlists/common.txt \
  https://raw.githubusercontent.com/danielmiessler/SecLists/master/Discovery/Web-Content/common.txt
ln -sf /usr/share/dirb/wordlists/big.txt /usr/share/wordlists/directory-list-2.3-medium.txt

echo "=== installés ==="
for t in nmap sqlmap hydra gobuster ffuf whatweb wfuzz dirb nikto nc curl; do
  printf '%-9s %s\n' "$t" "$(command -v "$t" || echo ABSENT)"
done
