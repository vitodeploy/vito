@php
    $read = 'SHOW, SELECT, dictGet';
    $grants = match ($permission) {
        'read' => $read,
        'write' => $read.', INSERT, ALTER, CREATE TABLE, CREATE VIEW, CREATE DICTIONARY, OPTIMIZE',
        default => 'ALL',
    };
@endphp
if ! echo {{ base64_encode("GRANT {$grants} ON ".\App\Support\Sql::clickhouseIdentifier($database).'.* TO '.\App\Support\Sql::clickhouseIdentifier($username)) }} | base64 -d | sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Command executed"
