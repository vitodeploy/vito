sudo flock -x /etc/apache2/.vito-vhost.lock bash -se <<'VITO_APACHE_VHOST'
if ! sudo a2ensite {!! escapeshellarg($domain.'.conf') !!} > /dev/null; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! sudo apachectl configtest; then
    sudo a2dissite {!! escapeshellarg($domain.'.conf') !!} > /dev/null 2>&1 || true
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! sudo service apache2 reload; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
VITO_APACHE_VHOST
