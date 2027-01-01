if ! sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml <<'EOSQL'
SELECT name FROM system.databases ORDER BY name FORMAT JSONCompactEachRow
EOSQL
then
    echo 'VITO_SSH_ERROR' && exit 1
fi
