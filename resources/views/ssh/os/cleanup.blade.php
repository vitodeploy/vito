sudo DEBIAN_FRONTEND=noninteractive apt-get update -y

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" autoremove --purge -y

sudo DEBIAN_FRONTEND=noninteractive apt-get clean -y

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" purge -y $(dpkg -l | grep '^rc' | awk '{print $2}')

sudo rm -rf /tmp/*

sudo DEBIAN_FRONTEND=noninteractive journalctl --vacuum-time=1d

echo "Cleanup completed."
