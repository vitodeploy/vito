@if($isDebian)
sudo apt-get update -y
sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y fail2ban python3-systemd nftables
@else
sudo add-apt-repository -y universe
sudo apt-get update -y
sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y fail2ban
@endif

@include('ssh.services.fail2ban.jail')

if ! sudo fail2ban-client -t; then
    echo "VITO_SSH_ERROR: invalid fail2ban configuration"
    exit 1
fi

sudo systemctl enable fail2ban
sudo systemctl restart fail2ban
