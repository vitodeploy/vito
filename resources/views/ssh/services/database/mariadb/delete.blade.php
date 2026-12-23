@php($sql = 'DROP DATABASE IF EXISTS '.\App\Support\Sql::identifier($name).';')
if ! echo {{ base64_encode($sql) }} | base64 -d | sudo mariadb --binary-mode; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Command executed"
