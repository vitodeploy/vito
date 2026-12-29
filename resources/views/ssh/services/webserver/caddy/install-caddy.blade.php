sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y \
    debian-keyring debian-archive-keyring apt-transport-https curl

@include('ssh.os.ensure-apt-source', $aptSource)

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install caddy certbot -y

sudo mkdir /etc/caddy/sites-available

sudo mkdir /etc/caddy/sites-enabled
