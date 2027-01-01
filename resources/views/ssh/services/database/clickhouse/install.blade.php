#!/bin/bash

CLICKHOUSE_UID=$(id -u clickhouse 2>/dev/null || true)
if [ "${CLICKHOUSE_UID:-0}" -ge 1000 ]; then
    echo 'VITO_SSH_ERROR: A Linux user named "clickhouse" already exists on this server and was not created by the ClickHouse package. Remove the "clickhouse" Linux account from the server, then install ClickHouse again.' && exit 1
fi

sudo DEBIAN_FRONTEND=noninteractive apt-get update
sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y ca-certificates curl gnupg

@include('ssh.os.ensure-apt-source', $aptSource)

printf 'Package: clickhouse-*\nPin: version %s.*\nPin-Priority: 990\n' '{{ $version }}' | sudo tee /etc/apt/preferences.d/vito-clickhouse > /dev/null

CANDIDATE=$(apt-cache policy clickhouse-server | awk '/Candidate:/ { print $2 }')
case "${CANDIDATE}" in
    {{ $version }}.*) ;;
    *)
        sudo rm -f /etc/apt/preferences.d/vito-clickhouse
        [ -n "$PRESENT" ] || sudo rm -f {!! $aptSource['file'] !!} {!! $aptSource['keyring'] !!}
        echo "VITO_SSH_ERROR: ClickHouse {{ $version }} packages are not available for $(dpkg --print-architecture) (apt candidate: ${CANDIDATE:-none})." && exit 1
        ;;
esac

if ! sudo DEBIAN_FRONTEND=noninteractive \
    apt-get -o Dpkg::Options::="--force-confdef" \
            -o Dpkg::Options::="--force-confold" \
    install -y clickhouse-server clickhouse-client; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

sudo mkdir -p /etc/clickhouse-server/config.d /etc/clickhouse-server/users.d /etc/clickhouse-client
sudo install -m 600 -o clickhouse -g clickhouse /dev/null /etc/clickhouse-server/config.d/vito.xml
sudo install -m 600 -o clickhouse -g clickhouse /dev/null /etc/clickhouse-server/users.d/vito.xml
sudo install -m 600 -o root -g root /dev/null /etc/clickhouse-client/vito.xml

sudo tee /etc/clickhouse-server/config.d/vito.xml > /dev/null <<'EOXML'
<clickhouse>
    <mysql_port remove="remove"/>
    <postgresql_port remove="remove"/>
    <interserver_http_port remove="remove"/>
    <remote_url_allow_hosts></remote_url_allow_hosts>
</clickhouse>
EOXML

PASSWORD=$(head -c 32 /dev/urandom | sha256sum | cut -d' ' -f1)
PASSWORD_HASH=$(printf %s "$PASSWORD" | sha256sum | cut -d' ' -f1)

sudo tee /etc/clickhouse-server/users.d/vito.xml > /dev/null <<EOXML
<clickhouse>
    <users>
        <default>
            <password remove="remove"/>
            <password_sha256_hex>${PASSWORD_HASH}</password_sha256_hex>
            <networks replace="replace">
                <ip>127.0.0.1</ip>
                <ip>::1</ip>
            </networks>
            <access_management>1</access_management>
        </default>
    </users>
</clickhouse>
EOXML

sudo tee /etc/clickhouse-client/vito.xml > /dev/null <<EOXML
<config>
    <host>127.0.0.1</host>
    <user>default</user>
    <password>${PASSWORD}</password>
    <database>system</database>
    <receive_timeout>86400</receive_timeout>
</config>
EOXML

sudo systemctl enable clickhouse-server
if ! sudo systemctl restart clickhouse-server; then
    sudo systemctl status clickhouse-server --no-pager || true
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! echo 'SELECT version()' | sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
