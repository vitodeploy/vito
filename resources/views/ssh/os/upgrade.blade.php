set -o pipefail 2>/dev/null || true
export LC_ALL=C
UPGRADE_LOG=$(mktemp)
KERNEL_LOG=$(mktemp)
trap 'rm -f "$UPGRADE_LOG" "$KERNEL_LOG"' EXIT
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get clean < /dev/null
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get update -o Acquire::AllowReleaseInfoChange::Label=true < /dev/null
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a UCF_FORCE_CONFFOLD=1 apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" upgrade -y < /dev/null | tee "$UPGRADE_LOG"
@if (($packages ?? '') !== '')
AUTO_MARKED=$(apt-mark showauto {!! $packageNames !!} 2>/dev/null || true)
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a UCF_FORCE_CONFFOLD=1 apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" -o APT::Get::Always-Include-Phased-Updates=true install --only-upgrade --no-remove -y {!! $packages !!} < /dev/null | tee -a "$UPGRADE_LOG"
if [ -n "$AUTO_MARKED" ]; then sudo apt-mark auto $AUTO_MARKED > /dev/null; fi
@endif
@if (($kernelPackages ?? '') !== '')
KERNEL_AUTO_MARKED=$(apt-mark showauto {!! $kernelPackageNames !!} 2>/dev/null || true)
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a UCF_FORCE_CONFFOLD=1 apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" -o APT::Get::Always-Include-Phased-Updates=true install --only-upgrade --no-remove -y {!! $kernelPackages !!} < /dev/null | tee "$KERNEL_LOG" | tee -a "$UPGRADE_LOG"
if [ -n "$KERNEL_AUTO_MARKED" ]; then sudo apt-mark auto $KERNEL_AUTO_MARKED > /dev/null; fi
@endif
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get autoremove -y < /dev/null
echo "Packages upgraded:$(grep -oE '^[0-9]+ upgraded' "$UPGRADE_LOG" | awk '{s+=$1} END {print s+0}')"
echo "Kernel upgraded:$(grep -oE '^[0-9]+ upgraded, [0-9]+ newly installed' "$KERNEL_LOG" | awk '{s+=$1+$3} END {print s+0}')"
echo "Reboot required:$([ -f /var/run/reboot-required ] && echo 1 || echo 0)"
