#!/usr/bin/env bash
# Mesure le débit (tok/s prompt et génération) d'un modèle MLX ou d'un fichier .gguf (llama-bench).
# Usage : scripts/bench-model.sh <id-HF-ou-chemin> [options mlx_lm.benchmark / llama-bench...]
# Défauts : 512 tokens de prompt, 256 générés, 3 essais.
# Charge le modèle une 2e fois : couper serve-model.sh avant si la RAM est juste.
# Hors-ligne par défaut, comme serve-model.sh.
set -euo pipefail
model="${1:?usage: $0 <id-HF-ou-chemin> [options...]}"; shift
if [[ "$model" == *.gguf ]]; then
  exec llama-bench -m "$model" -p 512 -n 256 -r 3 "$@"
fi
export HF_HUB_OFFLINE="${HF_HUB_OFFLINE:-1}"
exec "$(dirname "$0")/../.venv/bin/mlx_lm.benchmark" --model "$model" -p 512 -g 256 -n 3 "$@"
