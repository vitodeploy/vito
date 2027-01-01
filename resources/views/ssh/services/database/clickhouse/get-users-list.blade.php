if ! sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml <<'EOSQL'
SELECT u.name, '', groupArrayIf(assumeNotNull(d.database), d.database IS NOT NULL),
    transform(ifNull(min(d.level), 1), [1, 2, 3], ['read', 'write', 'admin'], 'read')
FROM system.users AS u LEFT JOIN (
    SELECT user_name, database, multiIf(
        hasAll(groupArray(toString(access_type)), ['SHOW', 'SELECT', 'dictGet', 'INSERT', 'ALTER', 'CREATE TABLE', 'CREATE VIEW', 'CREATE DICTIONARY', 'OPTIMIZE', 'DROP TABLE', 'DROP DATABASE', 'TRUNCATE']), 3,
        hasAll(groupArray(toString(access_type)), ['SHOW', 'SELECT', 'dictGet', 'INSERT', 'ALTER', 'CREATE TABLE', 'CREATE VIEW', 'CREATE DICTIONARY', 'OPTIMIZE']), 2,
        1) AS level
    FROM system.grants
    WHERE user_name IS NOT NULL AND database IN (SELECT name FROM system.databases WHERE name NOT IN ('default', 'system', 'information_schema', 'INFORMATION_SCHEMA')) AND (table IS NULL OR is_partial_revoke)
    GROUP BY user_name, database
    HAVING countIf(is_partial_revoke) = 0 AND has(groupArray(toString(access_type)), 'SELECT')
) AS d ON d.user_name = u.name
WHERE u.storage != 'users_xml' GROUP BY u.name ORDER BY u.name
SETTINGS join_use_nulls = 1 FORMAT JSONCompactEachRow
EOSQL
then
    echo 'VITO_SSH_ERROR' && exit 1
fi
