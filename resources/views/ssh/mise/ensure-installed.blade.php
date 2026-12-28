set -o pipefail 2>/dev/null || true
if command -v mise &> /dev/null; then
    echo "Mise is already installed"
    mise --version
    exit 0
fi
@if ($aptSource === null)
echo "VITO_APT_MSG|{!! \App\SSH\OS\AptSources::RESTORE_HELD !!}"
echo VITO_SSH_ERROR
exit 1
@else
sudo apt update -y && sudo apt install -y curl gnupg
@include('ssh.os.ensure-apt-source', $aptSource)
sudo apt install -y mise

mise --version
echo "Mise installed successfully"
@endif
