set -o pipefail 2>/dev/null || true
export LC_ALL=C
if [ "$(sudo sha256sum {!! $file !!} | cut -d' ' -f1)" != {!! $hash !!} ]@foreach ($rekey as $entry) || [ "$(sudo sha256sum {!! $entry['file'] !!} | cut -d' ' -f1)" != {!! $entry['hash'] !!} ]@endforeach; then
  echo VITO_STALE
@include('ssh.os.apt-repositories')
else
T=$(mktemp -d)
trap 'sudo rm -rf "$T"' EXIT
sudo mkdir -p "$T"/etc/sources.list.d "$T"/lists/partial "$T"/cache/archives/partial
sudo cp -rL /etc/apt/sources.list.d/. "$T/etc/sources.list.d/" 2>/dev/null || true
[ ! -f /etc/apt/sources.list ] || sudo cp /etc/apt/sources.list "$T/etc/"
@include('ssh.os.apt-key-install', ['keyring' => '"$T/target.gpg"', 'installGpg' => false])
@forelse ($rekey as $entry)
@include('ssh.os.apt-entry-rekey', [...$entry, 'path' => $entry['copy'], 'keyring' => '"$T/target.gpg"'])
@empty
@include('ssh.os.apt-entry-delete', ['file' => $copy])
@if ($arch)
ARCH_OPT=" arch=$(dpkg --print-architecture)"
@else
ARCH_OPT=""
@endif
[ -z "$(sudo tail -c1 {!! $targetCopy !!} 2>/dev/null)" ] || echo | sudo tee -a {!! $targetCopy !!} > /dev/null
printf 'deb [signed-by=%s%s] %s %s %s\n' "$T/target.gpg" "$ARCH_OPT" {!! $uri !!} {!! $suite !!} {!! $components !!} | sudo tee -a {!! $targetCopy !!} > /dev/null
@endforelse
printf '%s\n' '#clear APT::Update::Pre-Invoke;' '#clear APT::Update::Post-Invoke;' '#clear APT::Update::Post-Invoke-Success;' > "$T/clear.conf"
APT_OPTS=(-c "$T/clear.conf" -o Dir::Etc::sourcelist="$T/etc/sources.list" -o Dir::Etc::sourceparts="$T/etc/sources.list.d" -o Dir::State::Lists="$T/lists" -o Dir::Cache="$T/cache" -o APT::Sandbox::User=root)
DRY_UPDATE=$(sudo DEBIAN_FRONTEND=noninteractive apt-get "${APT_OPTS[@]}" update < /dev/null 2>&1) || true
echo VITO_DRY_UPDATE
printf '%s\n' "$DRY_UPDATE" | sed -E '{!! \App\SSH\OS\AptRepositories::REDACT !!}; s/^/|/'
echo
PKG_LIST="$T/packages"
@include('ssh.os.apt-source-packages')
@if ($rekey === [])
[ -z "$PKG_NOLIST" ] || echo VITO_DRY_NOLIST
@endif
[ -z "$PKG_FAIL" ] || echo "VITO_APT_MSG|$PKG_FAIL"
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
  printf '%s\n' "$SIM" | grep -E '^(E:|Error:|W:| )' | sed -E '{!! \App\SSH\OS\AptRepositories::REDACT !!}; s/^/|/' || true
fi
fi
