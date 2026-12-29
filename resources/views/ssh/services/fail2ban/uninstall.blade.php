sudo fail2ban-client unban --all > /dev/null 2>&1 || true
sudo systemctl disable --now fail2ban > /dev/null 2>&1 || true
sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" purge -y fail2ban > /dev/null 2>&1 || true
sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" autoremove -y > /dev/null 2>&1 || true
sudo rm -f /etc/fail2ban/jail.d/vito.local
