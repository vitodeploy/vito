#!/bin/bash

sudo systemctl stop postgresql 2>/dev/null || true
sudo service postgresql stop 2>/dev/null || true

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" purge -y postgresql-* 2>/dev/null || true
sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" autoremove -y 2>/dev/null || true
sudo DEBIAN_FRONTEND=noninteractive apt-get autoclean 2>/dev/null || true

sudo rm -f /etc/apt/sources.list.d/pgdg.list
sudo apt-key del ACCC4CF8 2>/dev/null || true

sudo DEBIAN_FRONTEND=noninteractive apt-get update
sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y wget lsb-release gnupg dirmngr ca-certificates locales

@if($isDebian)
sudo sed -i 's/^# *en_US.UTF-8 UTF-8/en_US.UTF-8 UTF-8/' /etc/locale.gen
@endif
sudo locale-gen en_US.UTF-8
sudo update-locale LANG=en_US.UTF-8
export LANG=en_US.UTF-8
export LC_ALL=en_US.UTF-8

@include('ssh.os.ensure-apt-source', $aptSource)

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y postgresql-{{ $version }}

sudo pg_dropcluster --stop {{ $version }} main 2>/dev/null || true
sudo pg_createcluster --start --locale en_US.UTF-8 {{ $version }} main -- --encoding=UTF8

sudo systemctl enable postgresql 2>/dev/null || true
sudo systemctl restart postgresql

sudo systemctl status postgresql --no-pager || true

if ! sudo -u postgres psql -c "SELECT version();"; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
