@php($account = \App\Support\Sql::literal($username).'@'.\App\Support\Sql::literal($host))
if ! echo {{ base64_encode('DROP USER IF EXISTS '.$account.';') }} | base64 -d | sudo mariadb --binary-mode; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! sudo mariadb -e "FLUSH PRIVILEGES"; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Command executed"
