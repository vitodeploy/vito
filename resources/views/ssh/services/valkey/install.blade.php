sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install valkey-server -y

sudo systemctl enable valkey-server

sudo systemctl start valkey-server
