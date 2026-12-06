echo "Starting local storage upload..."
echo {!! escapeshellarg('Source file: '.$src) !!}
echo {!! escapeshellarg('Destination directory: '.$destDir) !!}
echo {!! escapeshellarg('Destination file: '.$destFile) !!}

echo "Creating destination directory..."
mkdir -p {!! escapeshellarg($destDir) !!}

echo "Checking if source file exists..."
if ! test -f {!! escapeshellarg($src) !!}; then
    echo 'VITO_SSH_ERROR: Source file does not exist' && exit 1
fi

echo "Copying file to destination..."
cp {!! escapeshellarg($src) !!} {!! escapeshellarg($destFile) !!}

echo "Checking if destination file was created..."
if ! test -f {!! escapeshellarg($destFile) !!}; then
    echo 'VITO_SSH_ERROR: Destination file was not created' && exit 1
fi

echo "Local storage upload completed successfully!"
