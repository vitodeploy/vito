if ! sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml <<'EOSQL'
SELECT u.name, '', groupUniqArrayIf(assumeNotNull(g.database),
    g.database IN (SELECT name FROM system.databases) AND g.table IS NULL AND NOT g.is_partial_revoke)
FROM system.users AS u LEFT JOIN system.grants AS g ON g.user_name = u.name
WHERE u.storage != 'users_xml' GROUP BY u.name ORDER BY u.name
SETTINGS join_use_nulls = 1 FORMAT JSONCompactEachRow
EOSQL
then
    echo 'VITO_SSH_ERROR' && exit 1
fi
