@include('ssh.os.ensure-apt-source', $aptSource)

if ! sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y php{{ $version }} php{{ $version }}-fpm php{{ $version }}-mbstring php{{ $version }}-mysql php{{ $version }}-gd php{{ $version }}-xml php{{ $version }}-curl php{{ $version }}-gettext php{{ $version }}-zip php{{ $version }}-bcmath php{{ $version }}-soap php{{ $version }}-redis php{{ $version }}-sqlite3 php{{ $version }}-tokenizer php{{ $version }}-pgsql php{{ $version }}-pdo php{{ $version }}-intl; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! sudo sed -i 's/www-data/{{ $user }}/g' /etc/php/{{ $version }}/fpm/pool.d/www.conf; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

@include('ssh.services.php.graceful-fpm', ['version' => $version])

sudo systemctl enable php{{ $version }}-fpm

sudo systemctl restart php{{ $version }}-fpm
