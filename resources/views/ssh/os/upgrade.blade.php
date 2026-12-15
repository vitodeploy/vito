set -o pipefail 2>/dev/null || true
export LC_ALL=C
UPGRADE_LOG=$(mktemp)
KERNEL_LOG=$(mktemp)
SKIPPED_LOG=$(mktemp)
trap 'rm -f "$UPGRADE_LOG" "$KERNEL_LOG" "$SKIPPED_LOG"' EXIT
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get clean < /dev/null
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get update -o Acquire::AllowReleaseInfoChange::Label=true < /dev/null
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a UCF_FORCE_CONFFOLD=1 apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" upgrade -y < /dev/null | tee "$UPGRADE_LOG"
vito_current_pins() {
  status=0
  for pin in "$@"; do
    if [ "$(apt-cache policy "${pin%%=*}" 2>/dev/null | awk '/Candidate:/ {print $2; exit}')" = "${pin#*=}" ]; then
      printf '%s ' "$pin"
    else
      echo "Skipped ${pin%%=*}: approved version ${pin#*=} is no longer the candidate" >&2
      echo "${pin%%=*}" >> "$SKIPPED_LOG"
      status=1
    fi
  done
  return $status
}
@if (($packages ?? '') !== '')
HELD_BACK=$(vito_current_pins {!! $packages !!}) || true
if [ -n "$HELD_BACK" ]; then
  AUTO_MARKED=$(apt-mark showauto {!! $packageNames !!} 2>/dev/null || true)
  sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a UCF_FORCE_CONFFOLD=1 apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" -o APT::Get::Always-Include-Phased-Updates=true install --only-upgrade --no-remove -y $HELD_BACK < /dev/null | tee -a "$UPGRADE_LOG"
  if [ -n "$AUTO_MARKED" ]; then sudo apt-mark auto $AUTO_MARKED > /dev/null; fi
fi
@endif
@if (($kernelPackages ?? '') !== '')
KERNEL=$(vito_current_pins {!! $kernelPackages !!}) || { KERNEL=""; printf '%s\n' {!! $kernelPackageNames !!} >> "$SKIPPED_LOG"; }
if [ -n "$KERNEL" ]; then
  KERNEL_AUTO_MARKED=$(apt-mark showauto {!! $kernelPackageNames !!} 2>/dev/null || true)
  sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a UCF_FORCE_CONFFOLD=1 apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" -o APT::Get::Always-Include-Phased-Updates=true install --only-upgrade --no-remove -y $KERNEL < /dev/null | tee "$KERNEL_LOG" | tee -a "$UPGRADE_LOG"
  if [ -n "$KERNEL_AUTO_MARKED" ]; then sudo apt-mark auto $KERNEL_AUTO_MARKED > /dev/null; fi
fi
@endif
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get autoremove -y < /dev/null
echo "Packages upgraded:$(grep -oE '^[0-9]+ upgraded' "$UPGRADE_LOG" | awk '{s+=$1} END {print s+0}')"
sort -u "$SKIPPED_LOG" | sed 's/^/Skipped package:/'
echo "Kernel upgraded:$(grep -oE '^[0-9]+ upgraded, [0-9]+ newly installed' "$KERNEL_LOG" | awk '{s+=$1+$3} END {print s+0}')"
@include('ssh.os.reboot-required', ['isDebian' => $isDebian ?? false])
echo "Reboot required:$REBOOT_REQUIRED"
