set -o pipefail 2>/dev/null || true
export LC_ALL=C
if [ "$(sudo sha256sum {!! $file !!} | cut -d' ' -f1)" != {!! $hash !!} ]; then
  echo VITO_STALE
@include('ssh.os.apt-repositories')
else
T=$(mktemp -d)
trap 'sudo rm -rf "$T"' EXIT
PKG_LIST="$T/packages"
sudo mkdir -p "$T"/etc/sources.list.d "$T"/lists/partial "$T"/cache/archives/partial
sudo cp -rL /etc/apt/sources.list.d/. "$T/etc/sources.list.d/" 2>/dev/null || true
[ ! -f /etc/apt/sources.list ] || sudo cp /etc/apt/sources.list "$T/etc/"
@include('ssh.os.apt-entry-delete', ['file' => $copy])
@include('ssh.os.apt-key-install', ['keyring' => '"$T/target.gpg"', 'installGpg' => false])
@if ($arch)
ARCH_OPT=" arch=$(dpkg --print-architecture)"
@else
ARCH_OPT=""
@endif
[ -z "$(sudo tail -c1 {!! $targetCopy !!} 2>/dev/null)" ] || echo | sudo tee -a {!! $targetCopy !!} > /dev/null
printf 'deb [signed-by=%s%s] %s %s %s\n' "$T/target.gpg" "$ARCH_OPT" {!! $uri !!} {!! $suite !!} {!! $components !!} | sudo tee -a {!! $targetCopy !!} > /dev/null
printf '%s\n' '#clear APT::Update::Pre-Invoke;' '#clear APT::Update::Post-Invoke;' '#clear APT::Update::Post-Invoke-Success;' > "$T/clear.conf"
APT_OPTS=(-c "$T/clear.conf" -o Dir::Etc::sourcelist="$T/etc/sources.list" -o Dir::Etc::sourceparts="$T/etc/sources.list.d" -o Dir::State::Lists="$T/lists" -o Dir::Cache="$T/cache" -o APT::Sandbox::User=root)
DRY_UPDATE=$(sudo DEBIAN_FRONTEND=noninteractive apt-get "${APT_OPTS[@]}" update < /dev/null 2>&1) || true
echo VITO_DRY_UPDATE
printf '%s\n' "$DRY_UPDATE" | sed -E 's#://[^/[:space:]]*@#://#g; s/^/|/'
echo
: > "$PKG_LIST"
INDEXES=$(apt-get indextargets --format '$(FILENAME)' {!! $repoFilter !!} 'Created-By: Packages' 2>/dev/null || true)
if [ -z "$INDEXES" ]; then
  echo VITO_DRY_NOLIST
else
  ARCHS="$(dpkg --print-architecture) $(dpkg --print-foreign-architectures | tr '\n' ' ') all"
  for f in $INDEXES; do /usr/lib/apt/apt-helper cat-file "$f" 2>/dev/null || true; echo; done | awk -v archs="$ARCHS" 'BEGIN { n = split(archs, list, " "); for (i = 1; i <= n; i++) ok[list[i]] = 1 } /^Package: / { p = $2 } /^Architecture: / { a = $2 } /^$/ { if (p != "" && (a in ok)) print p; p = ""; a = "" }' | sort -u > "$T/names" || true
  dpkg-query -W -f='${db:Status-Abbrev} ${Package} ${Version}\n' 2>/dev/null | awk 'NR == FNR {names[$1] = 1; next} $1 == "ii" && ($2 in names) {print $2 " " $3}' "$T/names" - > "$T/candidates" || true
  while read -r name installed; do
    if ! MADISON=$(apt-cache madison "$name" < /dev/null 2>/dev/null); then
      echo "VITO_APT_MSG|Vito could not read package versions from apt (apt-cache madison failed)."
      break
    fi
    [ -n "$MADISON" ] || continue
    OFFERS=$(printf '%s\n' "$MADISON" | awk -F'|' -v v="$installed" -v m={!! $oldMatch !!} '{ gsub(/[[:space:]]/, "", $2) } index($3, m) { if ($2 == v) old = 1; next } $2 == v { other = 1; next } { versions = versions " " $2 } END { print NR == 0 ? "none" : (old ? "old" : (other ? "other" : ("versions" versions))) }' || true)
    case "$OFFERS" in
      old) echo "$name $installed" >> "$PKG_LIST" ;;
      versions*)
        NEWEST=1
        for candidate in ${OFFERS#versions}; do
          dpkg --compare-versions "$installed" gt "$candidate" || { NEWEST=0; break; }
        done
        [ "$NEWEST" = 0 ] || echo "$name $installed" >> "$PKG_LIST"
        ;;
      *) ;;
    esac
  done < "$T/candidates"
fi
SIM_PKGS=""
while read -r name installed; do
  [ -n "$name" ] || continue
  BEST=$(sudo apt-cache "${APT_OPTS[@]}" madison "$name" < /dev/null 2>/dev/null | awk -F'|' -v m={!! $match !!} 'index($3, m) { gsub(/[[:space:]]/, "", $2); print $2; exit }' || true)
  if [ -z "$BEST" ]; then
    STATUS=missing
  elif dpkg --compare-versions "$BEST" eq "$installed"; then
    STATUS=same
  elif dpkg --compare-versions "$BEST" gt "$installed"; then
    STATUS=newer
  else
    STATUS=older
  fi
  [ "$STATUS" = missing ] || SIM_PKGS="$SIM_PKGS $name"
  echo "VITO_DRY|$name|$installed|$BEST|$STATUS"
done < "$PKG_LIST"
if [ -z "$SIM_PKGS" ]; then
  echo "VITO_DRY_SIM|ok"
elif SIM=$(sudo DEBIAN_FRONTEND=noninteractive apt-get "${APT_OPTS[@]}" -o Debug::NoLocking=1 -s install $SIM_PKGS < /dev/null 2>&1); then
  echo "VITO_DRY_SIM|ok"
else
  echo "VITO_DRY_SIM|fail"
  printf '%s\n' "$SIM" | grep -E '^(E:|Error:|W:| )' | sed 's/^/|/' || true
fi
fi
