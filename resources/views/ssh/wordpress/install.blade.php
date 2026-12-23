if [ "{{ $isIsolated }}" == "true" ]; then
    cd /home/{{ $isolatedUsername }}
else
    cd /tmp
fi

if ! curl -sS -O https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! chmod +x wp-cli.phar; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if [ "{{ $isIsolated }}" == "true" ]; then
    mv wp-cli.phar /home/{{ $isolatedUsername }}/bin/
    ln -sf /home/{{ $isolatedUsername }}/bin/wp-cli.phar /home/{{ $isolatedUsername }}/bin/wp
else
    if ! sudo mv wp-cli.phar /usr/local/bin/wp; then
        echo 'VITO_SSH_ERROR' && exit 1
    fi
fi

rm -rf {{ $path }}

if ! wp --path={{ $path }} core download; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! wp --path={{ $path }} core config \
    --dbname={!! escapeshellarg($dbName) !!} \
    --dbuser={!! escapeshellarg($dbUser) !!} \
    --dbpass={!! escapeshellarg($dbPass ?? '') !!} \
    --dbhost="{{ $dbHost }}" \
    --dbprefix="{{ $dbPrefix }}"; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! wp --path={{ $path }} core install \
    --url="http://{{ $domain }}" \
    --title={!! escapeshellarg($title) !!} \
    --admin_user={!! escapeshellarg($username) !!} \
    --admin_password={!! escapeshellarg($password) !!} \
    --admin_email={!! escapeshellarg($email) !!}; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
