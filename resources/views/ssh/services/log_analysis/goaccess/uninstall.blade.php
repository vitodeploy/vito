sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" purge goaccess -y

sudo rm -rf /var/lib/goaccess

sudo rm -f /etc/apt/sources.list.d/goaccess.list /usr/share/keyrings/goaccess.gpg
