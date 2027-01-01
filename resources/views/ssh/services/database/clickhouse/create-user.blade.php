@php($sql = 'CREATE USER '.\App\Support\Sql::clickhouseIdentifier($username)." IDENTIFIED WITH sha256_hash BY '".hash('sha256', $password)."'")
if ! OUTPUT=$(echo {{ base64_encode($sql) }} | base64 -d | sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml 2>&1); then
    printf '%s\n' "$OUTPUT" | sed '/^(query:/,$d'
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "User created"
