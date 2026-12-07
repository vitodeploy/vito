sudo flock -x /etc/apache2/.vito-vhost.lock bash -se <<'VITO_APACHE_VHOST'
restore() {
    if [ -f {!! escapeshellarg($backup) !!} ]; then
        sudo mv -f {!! escapeshellarg($backup) !!} {!! escapeshellarg($path) !!}
    else
        sudo a2dissite {!! escapeshellarg($domain.'.conf') !!} > /dev/null 2>&1 || true
        sudo rm -f {!! escapeshellarg($path) !!}
    fi
    sudo rm -f {!! escapeshellarg($staged) !!}
    if ! sudo systemctl is-active --quiet apache2; then
        sudo systemctl restart apache2 || true
    fi
    echo 'VITO_SSH_ERROR'
}
trap restore ERR

if [ -f {!! escapeshellarg($path) !!} ]; then
    sudo cp -f {!! escapeshellarg($path) !!} {!! escapeshellarg($backup) !!}
fi

sudo mv -f {!! escapeshellarg($staged) !!} {!! escapeshellarg($path) !!}
sudo a2ensite {!! escapeshellarg($domain.'.conf') !!} > /dev/null
sudo apachectl configtest
sudo systemctl {{ $restart ? 'restart' : 'reload' }} apache2
sleep 2
sudo systemctl is-active --quiet apache2

trap - ERR
sudo rm -f {!! escapeshellarg($backup) !!}
VITO_APACHE_VHOST
