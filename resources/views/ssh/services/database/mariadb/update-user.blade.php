@php($account = \App\Support\Sql::literal($username).'@'.\App\Support\Sql::literal($host))
@if ($newPassword)
@php($sql = "ALTER USER {$account} IDENTIFIED BY '".addslashes($newPassword)."';")
if ! echo {{ base64_encode($sql) }} | base64 -d | sudo mariadb; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
@endif

@if ($newHost && $newHost != $host)
if ! echo {{ base64_encode("RENAME USER {$account} TO ".\App\Support\Sql::literal($username).'@'.\App\Support\Sql::literal($newHost).';') }} | base64 -d | sudo mariadb --binary-mode; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
@endif

if ! sudo mariadb -e "FLUSH PRIVILEGES"; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Command executed"