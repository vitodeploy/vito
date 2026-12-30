sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install supervisor -y

sudo systemctl enable supervisor

sudo systemctl start supervisor
