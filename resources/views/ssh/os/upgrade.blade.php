set -o pipefail 2>/dev/null || true
export LC_ALL=C
UPGRADE_LOG=$(mktemp)
KERNEL_LOG=$(mktemp)
SKIPPED_LOG=$(mktemp)
trap 'rm -f "$UPGRADE_LOG" "$KERNEL_LOG" "$SKIPPED_LOG"' EXIT
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get clean < /dev/null
@include('ssh.os.apt-update', ['lockWait' => 300])
@include('ssh.os.apt-update-output')
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a UCF_FORCE_CONFFOLD=1 apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" upgrade -y < /dev/null | tee "$UPGRADE_LOG"
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" autoremove -y < /dev/null
vito_current_pins() {
  status=0
  for pin in "$@"; do
    if [ "$(apt-cache policy "${pin%%=*}" 2>/dev/null | awk '/Candidate:/ {print $2; exit}')" = "${pin#*=}" ]; then
      printf '%s ' "$pin"
    else
      echo "Skipped ${pin%%=*}: approved version ${pin#*=} is no longer the candidate" >&2
      printf '%s|%s\n' "${pin%%=*}" "approved version ${pin#*=} is no longer the candidate" >> "$SKIPPED_LOG"
      status=1
    fi
  done
  return $status
}
@if (($packages ?? '') !== '' || ($kernelPackages ?? '') !== '')
vito_blocker() {
  if plan=$(DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a UCF_FORCE_CONFFOLD=1 apt-get -s -o Debug::NoLocking=1 -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" -o APT::Get::Always-Include-Phased-Updates=true install --only-upgrade "$@" 2>&1 < /dev/null); then
    removed=$(printf '%s\n' "$plan" | awk '/^Remv / {printf "%s%s", sep, $2; sep = ", "}')
    kernel=$(printf '%s\n' "$plan" | awk -v guard="$VITO_KERNEL_GUARD" -v kernel='{!! \App\SSH\OS\OS::KERNEL_PACKAGE !!}' 'guard == 1 && /^Inst / && $2 ~ kernel {printf "%s%s", sep, $2; sep = ", "}')
    if [ -n "$removed" ]; then echo "would remove $removed"; elif [ -n "$kernel" ]; then echo "needs kernel packages ($kernel): run the kernel update first, then approve this package again"; fi
  else
    printf '%s\n' "$plan" | awk '/^E: / {line = substr($0, 4)} END {print (line != "" ? line : "apt could not plan the upgrade")}'
  fi
}
vito_unblocked() {
  for pin in "$@"; do
    reason=$(vito_blocker "$pin") || reason="apt could not plan the upgrade"
    if [ -n "$reason" ]; then
      printf '%s|%s\n' "${pin%%=*}" "$reason" >> "$SKIPPED_LOG"
    else
      printf '%s ' "$pin"
    fi
  done
}
@endif
@if (($packages ?? '') !== '')
VITO_KERNEL_GUARD=1
HELD_BACK=$(vito_current_pins {!! $packages !!}) || true
HELD_BACK=$(vito_unblocked $HELD_BACK) || true
HELD_BACK_BLOCKER=""
if [ -n "$HELD_BACK" ]; then HELD_BACK_BLOCKER=$(vito_blocker $HELD_BACK) || HELD_BACK_BLOCKER="apt could not plan the upgrade"; fi
if [ -n "$HELD_BACK_BLOCKER" ]; then
  for pin in $HELD_BACK; do printf '%s|%s\n' "${pin%%=*}" "$HELD_BACK_BLOCKER" >> "$SKIPPED_LOG"; done
  HELD_BACK=""
fi
if [ -n "$HELD_BACK" ]; then
  AUTO_MARKED=$(apt-mark showauto {!! $packageNames !!} 2>/dev/null || true)
  sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a UCF_FORCE_CONFFOLD=1 apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" -o APT::Get::Always-Include-Phased-Updates=true install --only-upgrade --no-remove -y $HELD_BACK < /dev/null | tee -a "$UPGRADE_LOG"
  if [ -n "$AUTO_MARKED" ]; then sudo apt-mark auto $AUTO_MARKED > /dev/null; fi
fi
@endif
@if (($kernelPackages ?? '') !== '')
VITO_KERNEL_GUARD=0
KERNEL=$(vito_current_pins {!! $kernelPackages !!}) || { KERNEL=""; printf '%s|approved kernel version is no longer the candidate\n' {!! $kernelPackageNames !!} >> "$SKIPPED_LOG"; }
KERNEL_BLOCKER=""
if [ -n "$KERNEL" ]; then KERNEL_BLOCKER=$(vito_blocker $KERNEL) || KERNEL_BLOCKER="apt could not plan the upgrade"; fi
if [ -n "$KERNEL_BLOCKER" ]; then
  for name in {!! $kernelPackageNames !!}; do printf '%s|%s\n' "$name" "$KERNEL_BLOCKER" >> "$SKIPPED_LOG"; done
  KERNEL=""
fi
if [ -n "$KERNEL" ]; then
  KERNEL_AUTO_MARKED=$(apt-mark showauto {!! $kernelPackageNames !!} 2>/dev/null || true)
  sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a UCF_FORCE_CONFFOLD=1 apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" -o APT::Get::Always-Include-Phased-Updates=true install --only-upgrade --no-remove -y $KERNEL < /dev/null | tee "$KERNEL_LOG" | tee -a "$UPGRADE_LOG"
  if [ -n "$KERNEL_AUTO_MARKED" ]; then sudo apt-mark auto $KERNEL_AUTO_MARKED > /dev/null; fi
fi
@endif
echo "Packages upgraded:$(grep -oE '^[0-9]+ upgraded' "$UPGRADE_LOG" | awk '{s+=$1} END {print s+0}')"
sort -u "$SKIPPED_LOG" | sed 's/^/Skipped package:/'
echo "Kernel upgraded:$(grep -oE '^[0-9]+ upgraded, [0-9]+ newly installed' "$KERNEL_LOG" | awk '{s+=$1+$3} END {print s+0}')"
@include('ssh.os.reboot-required', ['isDebian' => $isDebian ?? false])
echo "Reboot required:$REBOOT_REQUIRED"
