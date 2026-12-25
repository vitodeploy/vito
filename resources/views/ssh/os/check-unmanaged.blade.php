if id -u vito >/dev/null 2>&1 && test -f /home/vito/vito/artisan; then
    echo 'vito_managed_host'
elif id -u vito >/dev/null 2>&1 || id -u {!! escapeshellarg($user) !!} >/dev/null 2>&1; then
    echo 'vito_managed_server'
else
    echo 'ok'
fi
