if ! echo {{ base64_encode('REVOKE ALL ON *.* FROM '.\App\Support\Sql::clickhouseIdentifier($username)) }} | base64 -d | sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Command executed"
