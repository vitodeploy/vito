@php($sql = 'CREATE USER IF NOT EXISTS '.\App\Support\Sql::literal($username).'@'.\App\Support\Sql::literal($host)." IDENTIFIED BY '".addslashes($password)."';")
if ! echo {{ base64_encode($sql) }} | base64 -d | sudo mariadb; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! sudo mariadb -e "FLUSH PRIVILEGES"; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Command executed"
