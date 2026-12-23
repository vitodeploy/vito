@php($sql = 'CREATE DATABASE IF NOT EXISTS '.\App\Support\Sql::identifier($name).' CHARACTER SET '.\App\Support\Sql::literal($charset).' COLLATE '.\App\Support\Sql::literal($collation).';')
if ! echo {{ base64_encode($sql) }} | base64 -d | sudo mariadb --binary-mode; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Command executed"
