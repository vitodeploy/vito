if ! echo {{ base64_encode('DROP USER IF EXISTS '.\App\Support\Sql::clickhouseIdentifier($username)) }} | base64 -d | sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "User deleted"
