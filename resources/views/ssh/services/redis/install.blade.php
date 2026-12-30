sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install redis-server -y

sudo systemctl enable redis-server

sudo systemctl start redis-server
