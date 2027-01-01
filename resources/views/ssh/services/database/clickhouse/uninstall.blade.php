sudo systemctl stop clickhouse-server 2>/dev/null || true

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" purge -y clickhouse-server clickhouse-client clickhouse-common-static || true

if dpkg -s clickhouse-server >/dev/null 2>&1; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

sudo rm -f /etc/systemd/system/multi-user.target.wants/clickhouse-server.service
sudo systemctl daemon-reload || true

sudo rm -rf /etc/clickhouse-server
sudo rm -rf /etc/clickhouse-client
sudo rm -rf /var/lib/clickhouse
sudo rm -rf /var/log/clickhouse-server
sudo rm -f /etc/security/limits.d/clickhouse.conf
sudo rm -f /usr/bin/clickhouse-disks /usr/bin/clickhouse-git-import

sudo rm -f /etc/apt/preferences.d/vito-clickhouse
sudo rm -f /etc/apt/sources.list.d/clickhouse.list
sudo rm -f /usr/share/keyrings/clickhouse-keyring.gpg
