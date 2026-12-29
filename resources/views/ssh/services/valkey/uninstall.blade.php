sudo systemctl stop valkey-server

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" remove valkey-server -y

sudo rm -rf /etc/valkey
sudo rm -rf /var/lib/valkey
sudo rm -rf /var/log/valkey
sudo rm -rf /var/run/valkey

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" autoremove -y

sudo DEBIAN_FRONTEND=noninteractive sudo apt-get autoclean -y
