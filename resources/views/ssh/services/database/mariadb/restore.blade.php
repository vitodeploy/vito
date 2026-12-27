if ! bash -c 'set -o pipefail; gunzip -c "$2" | LC_ALL=C sed "1{/^\/\*M\{0,1\}!999999.- enable the sandbox mode/d}" | sudo DEBIAN_FRONTEND=noninteractive mariadb --binary-mode -u root --database="$1"' _ {!! escapeshellarg($database) !!} {!! escapeshellarg($path) !!}; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

rm -f {!! escapeshellarg($path) !!}
