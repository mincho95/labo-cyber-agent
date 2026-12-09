# Paramètres partagés par lab-start, lab-stop et lab-watchdog (sourcé, pas exécuté).
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STATE="$ROOT/var/lab"          # pid du superviseur et du serveur MLX (gitignoré)
mkdir -p "$STATE" "$ROOT/logs"
UTMCTL=/Applications/UTM.app/Contents/MacOS/utmctl
LAB_VMS=(lab-cibles lab-agent)  # HomeAssistant n'est jamais touchée
OLLAMA_SVC="gui/$(id -u)/fr.maison.ollama"
OLLAMA_PLIST="$HOME/Library/LaunchAgents/fr.maison.ollama.plist"
OLLAMA_URL=http://127.0.0.1:11436
GEMMA_MODEL=gemma4:26b

log() { echo "[$(date '+%F %T')] $(basename "$0"): $*" | tee -a "$ROOT/logs/lab.log" >&2; }
AGENT_IP=192.168.128.11          # lab-agent (réseau host-only)
ADMIN_KEY="$HOME/.ssh/labo_cyber_ed25519"  # compte paul (sudo) des VM
