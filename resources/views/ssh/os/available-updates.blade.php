set -o pipefail 2>/dev/null || true
export LC_ALL=C
SIMULATION=$(mktemp)
INSTALLABLE=$(mktemp)
PINNED=$(mktemp)
UPGRADABLE=$(mktemp)
trap 'rm -f "$SIMULATION" "$INSTALLABLE" "$PINNED" "$UPGRADABLE"' EXIT
sudo DEBIAN_FRONTEND=noninteractive apt-get update -o Acquire::AllowReleaseInfoChange::Label=true < /dev/null > /dev/null 2>&1
SIMULATED=1
apt-get -s -o Debug::NoLocking=1 upgrade < /dev/null > "$SIMULATION" 2>/dev/null || SIMULATED=0
awk '/^Inst /{print $2}' "$SIMULATION" > "$INSTALLABLE"
apt-mark showhold 2>/dev/null | awk '{print $1}' > "$PINNED" || true
if ! sudo DEBIAN_FRONTEND=noninteractive apt list --upgradable < /dev/null > "$UPGRADABLE" 2>/dev/null; then
  echo "Unable to list upgradable packages" >&2
  exit 1
fi
PACKAGES=$(awk -v native="$(dpkg --print-architecture)" -v kernel='^linux-(image|headers|modules|modules-extra|generic|virtual|lowlatency|hwe|tools|cloud-tools|aws|azure|gcp|oracle|kvm)' '
  FILENAME == ARGV[1] { pinned[$1] = 1; next }
  FILENAME == ARGV[2] { inst[$1] = 1; next }
  /\[upgradable from: / {
    split($1, p, "/"); name = ($3 == native || $3 == "all") ? p[1] : p[1] ":" $3
    if ((name in pinned) || seen[name]++) next; cur = $NF; sub(/\]$/, "", cur)
    kind = (name in inst) ? "regular" : ((p[1] ~ kernel) ? "kernel" : "held_back")
    print "VITO_PKG|" name "|" cur "|" $2 "|" p[2] "|" kind
  }' "$PINNED" "$INSTALLABLE" "$UPGRADABLE")
printf '%s\n' "$PACKAGES"
echo "Available updates:$(printf '%s\n' "$PACKAGES" | grep -cE '\|(regular|held_back)$' || true)"
echo "Kernel updates:$(printf '%s\n' "$PACKAGES" | grep -c '|kernel$' || true)"
echo "Packages classified:$SIMULATED"
