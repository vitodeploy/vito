if ! echo {{ base64_encode('DROP DATABASE IF EXISTS '.\App\Support\Sql::clickhouseIdentifier($name).' SYNC SETTINGS max_table_size_to_drop=0, max_partition_size_to_drop=0') }} | base64 -d | sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Database deleted"
