mkdir -p ~/.ssh
chmod 700 ~/.ssh
exec 9> ~/.ssh/.vito-authorized-keys.lock
flock -w 60 9
touch ~/.ssh/authorized_keys
if [ -n "$(tail -c 1 ~/.ssh/authorized_keys)" ]; then
    echo >> ~/.ssh/authorized_keys
fi
if ! grep -qxF -- {!! escapeshellarg($key) !!} ~/.ssh/authorized_keys && ! printf '%s\n' {!! escapeshellarg($key) !!} >> ~/.ssh/authorized_keys; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
chmod 600 ~/.ssh/authorized_keys
