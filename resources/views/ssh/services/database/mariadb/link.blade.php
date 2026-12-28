@php
    $grants = match($permission ?? 'admin') {
        'read' => 'SELECT, SHOW VIEW',
        'write' => 'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, LOCK TABLES, REFERENCES, SHOW VIEW, TRIGGER, CREATE VIEW, EXECUTE',
        default => 'ALL PRIVILEGES'
    };
    $account = \App\Support\Sql::literal($username).'@'.\App\Support\Sql::literal($host);
    $plain = \App\Support\Sql::identifier($database).'.*';
    $tables = \App\Support\Sql::grantPattern($database).'.*';
@endphp

if ! echo {{ base64_encode("REVOKE ALL PRIVILEGES ON {$plain} FROM {$account};\nREVOKE ALL PRIVILEGES ON {$tables} FROM {$account};") }} | base64 -d | sudo mariadb --binary-mode --force; then
    true
fi

if ! echo {{ base64_encode("GRANT {$grants} ON {$tables} TO {$account};") }} | base64 -d | sudo mariadb --binary-mode; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! sudo mariadb -e "FLUSH PRIVILEGES"; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Command executed"
