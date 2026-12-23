if ! sudo install -d -m 700 {!! escapeshellarg($path) !!}; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! printf '%s\n' {!! escapeshellarg($certificate) !!} | sudo tee {!! escapeshellarg($certificatePath) !!} > /dev/null; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! printf '%s\n' {!! escapeshellarg($pk) !!} | sudo tee {!! escapeshellarg($pkPath) !!} > /dev/null; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

if ! sudo chmod 600 {!! escapeshellarg($pkPath) !!}; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo "Successfully received certificate"
