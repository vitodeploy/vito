sudo flock -x /etc/apache2/.vito-vhost.lock bash -se <<'VITO_APACHE_VHOST'
was_enabled=0
if [ -e {!! escapeshellarg('/etc/apache2/sites-enabled/'.$domain.'.conf') !!} ]; then
    was_enabled=1
fi

was_active=0
if sudo systemctl is-active --quiet apache2; then
    was_active=1
fi

restore() {
    if [ -f {!! escapeshellarg($backup) !!} ]; then
        sudo mv -f {!! escapeshellarg($backup) !!} {!! escapeshellarg($path) !!}
    else
        sudo rm -f {!! escapeshellarg($path) !!}
    fi
    if [ "$was_enabled" = 0 ]; then
        sudo a2dissite {!! escapeshellarg($domain.'.conf') !!} > /dev/null 2>&1 || true
    fi
    sudo rm -f {!! escapeshellarg($staged) !!}
    if [ "$was_active" = 1 ] && ! sudo systemctl is-active --quiet apache2; then
        sudo systemctl restart apache2 || true
    fi
    echo 'VITO_SSH_ERROR'
}

if [ -f {!! escapeshellarg($path) !!} ]; then
    if ! sudo cp -f {!! escapeshellarg($path) !!} {!! escapeshellarg($backup) !!}; then
        sudo rm -f {!! escapeshellarg($backup) !!} {!! escapeshellarg($staged) !!}
        echo 'VITO_SSH_ERROR' && exit 1
    fi
fi

trap restore ERR

sudo mv -f {!! escapeshellarg($staged) !!} {!! escapeshellarg($path) !!}
sudo a2ensite {!! escapeshellarg($domain.'.conf') !!} > /dev/null
sudo apachectl configtest
sudo systemctl {{ $restart ? 'restart' : 'reload' }} apache2
sleep 2
sudo systemctl is-active --quiet apache2

trap - ERR
sudo rm -f {!! escapeshellarg($backup) !!}
VITO_APACHE_VHOST
