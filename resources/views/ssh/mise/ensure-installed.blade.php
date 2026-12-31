set -o pipefail 2>/dev/null || true
if command -v mise &> /dev/null; then
@if ($aptSource !== null && $minimumVersion !== null)
    MISE_VERSION=$(dpkg-query -W -f='${Version}' mise 2>/dev/null || true)
    if [ -z "$MISE_VERSION" ] || dpkg --compare-versions "$MISE_VERSION" ge {!! escapeshellarg($minimumVersion) !!} || [ -n "$(apt-mark showhold mise 2>/dev/null)" ]; then
@endif
    echo "Mise is already installed"
    mise --version
    exit 0
@if ($aptSource !== null && $minimumVersion !== null)
    fi
    echo "Mise $MISE_VERSION is older than "{!! escapeshellarg($minimumVersion) !!}", upgrading it"
@endif
fi
@if ($aptSource === null)
echo "VITO_APT_MSG|{!! \App\SSH\OS\AptSources::RESTORE_HELD !!}"
echo VITO_SSH_ERROR
exit 1
@else
sudo apt update -y && sudo DEBIAN_FRONTEND=noninteractive apt -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y curl gnupg
@include('ssh.os.ensure-apt-source', $aptSource)
sudo DEBIAN_FRONTEND=noninteractive apt -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y mise

mise --version
echo "Mise installed successfully"
@endif
