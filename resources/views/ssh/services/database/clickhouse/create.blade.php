if ! echo {{ base64_encode('CREATE DATABASE '.\App\Support\Sql::clickhouseIdentifier($name)) }} | base64 -d | sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Database created"
