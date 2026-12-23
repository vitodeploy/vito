if ! echo {{ base64_encode('DROP USER '.(($managed ?? false) ? 'IF EXISTS ' : '').\App\Support\Sql::identifier($username, '"').';') }} | base64 -d | sudo -u postgres psql -v ON_ERROR_STOP=1; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "User deleted"
