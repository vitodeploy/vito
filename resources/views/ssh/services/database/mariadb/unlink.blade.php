@php($account = \App\Support\Sql::literal($username).'@'.\App\Support\Sql::literal($host))
echo {{ base64_encode('REVOKE ALL PRIVILEGES, GRANT OPTION FROM '.$account.';') }} | base64 -d | sudo mariadb --binary-mode 2>/dev/null || true

if ! sudo mariadb -e "FLUSH PRIVILEGES"; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Command executed"
