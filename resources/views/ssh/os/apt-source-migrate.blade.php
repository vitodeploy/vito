export LC_ALL=C
@if ($targetHash !== null)
if [ "$(sudo sha256sum {!! $file !!} | cut -d' ' -f1)" != {!! $hash !!} ] || [ "$(sudo sha256sum {!! $targetFile !!} 2>/dev/null | cut -d' ' -f1)" != {!! $targetHash !!} ]; then
@else
if [ "$(sudo sha256sum {!! $file !!} | cut -d' ' -f1)" != {!! $hash !!} ] || sudo test -e {!! $targetFile !!}; then
@endif
  echo VITO_STALE
@include('ssh.os.apt-repositories')
elif sudo test -L {!! $targetFile !!}; then
  echo "VITO_APT_MSG|$(printf '%s' {!! $targetFile !!}) is a symbolic link. Vito does not change linked apt files; replace it with a regular file and try again."
  echo VITO_SSH_ERROR
  exit 1
else
T=$(mktemp -d)
PKG_LIST="$T/packages"
@include('ssh.os.apt-source-packages')
PKG_NOW=$(sort -u "$PKG_LIST")
rm -rf "$T"
[ -z "$PKG_NOLIST" ] || PKG_FAIL="The package lists for this source are missing. Run the check again."
if [ -n "$PKG_FAIL" ]; then
  echo "VITO_APT_MSG|$PKG_FAIL"
  echo VITO_SSH_ERROR
  exit 1
fi
if [ "$PKG_NOW" != {!! $checkedPackages !!} ]; then
  echo "VITO_APT_MSG|The packages installed from this source changed since the check. Run the check again."
  echo VITO_SSH_ERROR
  exit 1
fi
B=$(sudo mktemp -d /var/backups/vito-apt-XXXXXX)
sudo cp -a {!! $file !!} "$B/source"
TARGET_PRESENT=0
if sudo test -e {!! $targetFile !!}; then sudo cp -a {!! $targetFile !!} "$B/target"; TARGET_PRESENT=1; fi
KEYRING_PRESENT=0
if sudo test -e {!! $keyring !!}; then sudo cp -a {!! $keyring !!} "$B/keyring"; KEYRING_PRESENT=1; fi
MIGRATED=0
vito_finish() {
  set +e
  RESTORED=1
  if [ "$MIGRATED" != 1 ]; then
    if [ "$TARGET_PRESENT" = 1 ]; then sudo cp -a "$B/target" {!! $targetFile !!} || RESTORED=0; else sudo rm -f {!! $targetFile !!} || RESTORED=0; fi
    sudo cp -a "$B/source" {!! $file !!} || RESTORED=0
    if [ "$KEYRING_PRESENT" = 1 ]; then sudo cp -a "$B/keyring" {!! $keyring !!} || RESTORED=0; else sudo rm -f {!! $keyring !!} || RESTORED=0; fi
    sudo DEBIAN_FRONTEND=noninteractive apt-get update < /dev/null > /dev/null 2>&1
    if [ "$RESTORED" = 1 ]; then
      echo VITO_APT_ROLLED_BACK
    else
      echo VITO_APT_RESTORE_FAILED
      echo "VITO_APT_MSG|Vito could not restore the original apt files. Backups are kept in $B."
    fi
  fi
  [ "$RESTORED" != 1 ] || sudo rm -rf "$B"
  set -e
}
trap vito_finish EXIT
@include('ssh.os.apt-key-install')
@include('ssh.os.apt-entry-delete')
@if ($arch)
ARCH_OPT=" arch=$(dpkg --print-architecture)"
@else
ARCH_OPT=""
@endif
! sudo test -s {!! $targetFile !!} || [ -z "$(sudo tail -c1 {!! $targetFile !!})" ] || echo | sudo tee -a {!! $targetFile !!} > /dev/null
printf 'deb [signed-by=%s%s] %s %s %s\n' {!! $keyring !!} "$ARCH_OPT" {!! $uri !!} {!! $suite !!} {!! $components !!} | sudo tee -a {!! $targetFile !!} > /dev/null
sudo chmod 644 {!! $targetFile !!}
@include('ssh.os.apt-update')
TARGET_ERRORS=$( { printf '%s\n' "$APT_UPDATE" | grep -E '^(Err:|E:|Error:)|GPG error:|OpenPGP signature verification failed:|is not signed' | grep -F {!! $match !!}; printf '%s\n' "$APT_UPDATE" | grep -E '^(E:|Error:)' | grep -F {!! $targetFile !!}; printf '%s\n' "$APT_UPDATE" | grep -E '^(E:|Error:).*(Malformed entry|The list of sources could not be read|Conflicting values set for option|Type .* is not known)'; } | awk '!seen[$0]++' || true)
if [ -z "$TARGET_ERRORS" ] && ! printf '%s\n' "$APT_UPDATE" | grep -E '^(Hit|Get):' | grep -qF {!! $match !!}; then
  TARGET_ERRORS="Vito could not confirm that apt read the new source."
fi
if [ -n "$TARGET_ERRORS" ]; then
  echo "VITO_APT_MSG|$(printf '%s\n' "$TARGET_ERRORS" | head -n 1 | sed -E 's#://[^/[:space:]]*@#://#g')"
  vito_finish
  trap - EXIT
@include('ssh.os.apt-sources')
else
  MIGRATED=1
  vito_finish
  trap - EXIT
@include('ssh.os.apt-sources')
@include('ssh.os.apt-update-output')
fi
fi
