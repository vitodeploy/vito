sudo apt-get update -y
sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y wireguard wireguard-tools

if ! command -v wg >/dev/null 2>&1; then
    echo "VITO_SSH_ERROR: wireguard installation failed"
    exit 1
fi
