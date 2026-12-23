if ! echo {{ base64_encode('DROP DATABASE IF EXISTS '.\App\Support\Sql::identifier($name, '"').';') }} | base64 -d | sudo -u postgres psql -v ON_ERROR_STOP=1; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Database deleted"
