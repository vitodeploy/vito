#!/bin/bash

sudo rm -f /etc/apt/sources.list.d/mysql.list
sudo rm -f /etc/apt/trusted.gpg.d/mysql.gpg

sudo DEBIAN_FRONTEND=noninteractive apt-get update
sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y wget lsb-release gnupg dirmngr ca-certificates

@include('ssh.os.ensure-apt-source', $aptSource)

CODENAME=$(lsb_release -sc)

CANDIDATE=$(apt-cache policy mysql-server | awk '/Candidate:/ { print $2 }')
case "${CANDIDATE}" in
    {{ $version }}.*) ;;
    *)
        [ -n "$PRESENT" ] || sudo rm -f {!! $aptSource['file'] !!} {!! $aptSource['keyring'] !!}
        echo "VITO_SSH_ERROR: MySQL {{ $version }} packages are not available for $(dpkg --print-architecture) on ${CODENAME} (apt candidate: ${CANDIDATE:-none}). Use MariaDB or PostgreSQL on this server." && exit 1
        ;;
esac

sudo systemctl stop mysql 2>/dev/null || true
sudo systemctl stop mysql.service 2>/dev/null || true

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" purge -y mysql-server mysql-server-* mysql-client mysql-common mysql-community-server 2>/dev/null || true
sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" autoremove -y 2>/dev/null || true
sudo DEBIAN_FRONTEND=noninteractive apt-get autoclean 2>/dev/null || true

sudo DEBIAN_FRONTEND=noninteractive \
    apt-get -o Dpkg::Options::="--force-confdef" \
            -o Dpkg::Options::="--force-confold" \
    install -y mysql-server

sudo systemctl unmask mysql.service
sudo systemctl enable mysql
sudo systemctl start mysql

if ! sudo mysql -e "ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket;"; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! sudo mysql -e "FLUSH PRIVILEGES"; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
