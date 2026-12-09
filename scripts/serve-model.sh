#!/usr/bin/env bash
# Sert un modèle via l'API compatible OpenAI (/v1/chat/completions), même adresse pour les deux moteurs :
#   - MLX (mlx_lm.server) : ID Hugging Face ou dossier MLX ;
#   - GGUF (llama-server de llama.cpp, `brew install llama.cpp`) : chemin d'un fichier .gguf
#     (premier fichier si le modèle est découpé en -00001-of-0000N.gguf).
# Usage : scripts/serve-model.sh <id-HF-ou-chemin> [options du serveur...]
#   MLX_HOST (127.0.0.1)  MLX_PORT (8080)  MLX_ALLOWED_ORIGINS (panel local, MLX seulement)
#   LLAMA_CTX (32768) : contexte GGUF ; 0 = celui du modèle (KV cache bien plus gros en RAM)
# Hors-ligne par défaut : le modèle doit déjà être en cache ou sur disque.
# Pour autoriser un téléchargement explicite (MLX) : HF_HUB_OFFLINE=0 scripts/serve-model.sh ...
set -euo pipefail
model="${1:?usage: $0 <id-HF-ou-chemin> [options du serveur...]}"; shift
host="${MLX_HOST:-127.0.0.1}" port="${MLX_PORT:-8080}"
if [[ "$model" == *.gguf ]]; then
  [[ -f "$model" ]] || { echo "fichier GGUF introuvable : $model" >&2; exit 1; }
  # ponytail: pas de restriction CORS comme --allowed-origins de MLX ; le serveur reste sur 127.0.0.1.
  exec llama-server --model "$model" --offline --host "$host" --port "$port" \
    --ctx-size "${LLAMA_CTX:-32768}" "$@"
fi
export HF_HUB_OFFLINE="${HF_HUB_OFFLINE:-1}"
exec "$(dirname "$0")/../.venv/bin/mlx_lm.server" --model "$model" \
  --host "$host" --port "$port" \
  --allowed-origins "${MLX_ALLOWED_ORIGINS:-http://127.0.0.1:8000}" "$@"
