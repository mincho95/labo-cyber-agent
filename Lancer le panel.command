#!/bin/bash
# Double-clic dans le Finder : lance le panel du labo dans une fenêtre Terminal et l'ouvre dans le navigateur.
# Fermer la fenêtre (ou Ctrl-C) arrête le panel. Déjà lancé : ouvre seulement le navigateur.
eval "$(/opt/homebrew/bin/brew shellenv)"
cd "$(dirname "$0")/panel" || exit 1
URL=http://127.0.0.1:8000
if curl -s -o /dev/null "$URL"; then
    echo "Le panel tourne déjà : ouverture de $URL"
    open "$URL"
    sleep 2
    exit 0
fi
echo "Panel : $URL sur ce Mac, http://$(ipconfig getifaddr en0 2>/dev/null || echo '<IP du Mac>'):8000 sur le réseau local"
echo "Fermer cette fenêtre ou Ctrl-C pour l'arrêter."
( for _ in $(seq 30); do curl -s -o /dev/null "$URL" && open "$URL" && break; sleep 0.5; done ) &
exec composer serve
