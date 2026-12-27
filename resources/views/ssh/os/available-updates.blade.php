set -o pipefail 2>/dev/null || true
export LC_ALL=C
SIMULATION=$(mktemp)
INSTALLABLE=$(mktemp)
PINNED=$(mktemp)
UPGRADABLE=$(mktemp)
trap 'rm -f "$SIMULATION" "$INSTALLABLE" "$PINNED" "$UPGRADABLE"' EXIT
@include('ssh.os.apt-update', ['lockWait' => 20])
@include('ssh.os.apt-sources')
@include('ssh.os.apt-update-output')
SIMULATED=1
apt-get -s -o Debug::NoLocking=1 upgrade < /dev/null > "$SIMULATION" 2>/dev/null || SIMULATED=0
awk '/^Inst /{print $2}' "$SIMULATION" > "$INSTALLABLE"
apt-mark showhold 2>/dev/null | awk '{print $1}' > "$PINNED" || true
if ! sudo DEBIAN_FRONTEND=noninteractive apt list --upgradable < /dev/null > "$UPGRADABLE" 2>/dev/null; then
  if grep -qE 'The list of sources could not be read|Malformed entry|Conflicting values set for option' <<< "$APT_UPDATE"; then
    echo "VITO_PACKAGES_UNAVAILABLE"
    exit 0
  fi
  echo "Unable to list upgradable packages" >&2
  exit 1
fi
echo VITO_APT_PKGS_BEGIN
NATIVE=$(dpkg --print-architecture)
apt-get indextargets --format '$(FILENAME) $(ARCHITECTURE) $(REPO_URI) $(RELEASE) $(COMPONENT)' 'Created-By: Packages' 2>/dev/null | sed -E '{!! \App\SSH\OS\AptRepositories::REDACT !!}' | while read -r f arch uri suite component; do
  [ -n "$suite" ] || continue
  if [ -e "$f" ]; then
    echo "VITO_TARGET $uri $suite $component"
    /usr/lib/apt/apt-helper cat-file "$f" 2>/dev/null | grep -E '^(Package|Architecture|Version):' || true
  elif [ "$arch" = "$NATIVE" ] || [ "$arch" = all ]; then
    echo "VITO_MISSING $uri $suite $component"
  fi
done | timeout 30 awk '
  function flush() {
    if (p != "" && key != "") {
      if (((p " " a " " v) in inst) && !((p SUBSEP a SUBSEP key) in seen)) { seen[p, a, key] = 1; sig[p SUBSEP a] = sig[p SUBSEP a] "|" key }
      if (((p SUBSEP a) in cand) && cand[p SUBSEP a] == v && !((p SUBSEP a SUBSEP key) in seencand)) { seencand[p, a, key] = 1; csig[p SUBSEP a] = csig[p SUBSEP a] "|" key }
    }
    p = ""; a = ""; v = ""
  }
  FILENAME == ARGV[1] { if (substr($1, 2, 1) == "i") inst[$2 " " $3 " " $4] = 1; next }
  FILENAME == ARGV[2] { if (/\[upgradable from: /) { split($1, q, "/"); sub(/:.*/, "", q[1]); cand[q[1] SUBSEP $3] = $2 } next }
  $1 == "VITO_TARGET" { flush(); key = $2 " " $3 " " $4; lists[key] = 1; next }
  $1 == "VITO_MISSING" { flush(); key = ""; missing[$2 " " $3 " " $4] = 1; next }
  $1 == "Package:" { flush(); p = $2; next }
  $1 == "Architecture:" { a = $2; next }
  $1 == "Version:" { v = $2; next }
  END { flush(); for (k in lists) if (!(k in missing)) print "VITO_APT_LIST|" k; for (p in sig) n[sig[p]]++; for (p in csig) if (!(p in sig)) n[csig[p]]++; for (s in n) print "VITO_APT_PKGS|" n[s] s; print "VITO_APT_PKGS_DONE" }
' <(dpkg-query -W -f='${db:Status-Abbrev} ${Package} ${Architecture} ${Version}\n' 2>/dev/null) "$UPGRADABLE" - || true
PACKAGES=$(awk -v native="$(dpkg --print-architecture)" -v kernel='{!! \App\SSH\OS\OS::KERNEL_PACKAGE !!}' '
  FILENAME == ARGV[1] { pinned[$1] = 1; next }
  FILENAME == ARGV[2] { inst[$1] = 1; next }
  /\[upgradable from: / {
    split($1, p, "/"); base = p[1]; sub(/:.*/, "", base); name = ($3 == native || $3 == "all") ? base : base ":" $3
    if ((name in pinned) || seen[name]++) next; cur = $NF; sub(/\]$/, "", cur)
    kind = (name in inst) ? "regular" : ((base ~ kernel) ? "kernel" : "held_back")
    print "VITO_PKG|" name "|" cur "|" $2 "|" p[2] "|" kind
  }' "$PINNED" "$INSTALLABLE" "$UPGRADABLE")
printf '%s\n' "$PACKAGES"
echo "Available updates:$(printf '%s\n' "$PACKAGES" | grep -cE '\|(regular|held_back)$' || true)"
echo "Kernel updates:$(printf '%s\n' "$PACKAGES" | grep -c '|kernel$' || true)"
echo "Packages classified:$SIMULATED"
