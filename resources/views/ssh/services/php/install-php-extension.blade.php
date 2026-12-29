sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y php{{ $version }}-{{ $name }}

sudo service php{{ $version }}-fpm restart

php{{ $version }} -m
