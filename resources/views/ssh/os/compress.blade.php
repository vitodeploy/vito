echo "Starting compression..."
echo {!! escapeshellarg('Source path: '.$sourcePath) !!}
echo {!! escapeshellarg('Archive path: '.$zipPath) !!}

if ! test -e {!! escapeshellarg($sourcePath) !!}; then
    echo 'VITO_SSH_ERROR: Source path does not exist' && exit 1
fi

ITEM_NAME=$(basename {!! escapeshellarg($sourcePath) !!})
PARENT_DIR=$(dirname {!! escapeshellarg($sourcePath) !!})

echo "Item name: $ITEM_NAME"
echo "Parent directory: $PARENT_DIR"

GZIP=$(command -v pigz || echo gzip)
if [ "$(basename "$GZIP")" = "pigz" ]; then
    echo "Compressing with tar + pigz (parallel)"
else
    echo "Compressing with tar + gzip (pigz not installed, install pigz for faster parallel compression)"
fi

START=$SECONDS
if ! tar -I "$GZIP" -cf {!! escapeshellarg($zipPath) !!} -C "$PARENT_DIR" "$ITEM_NAME"; then
    echo 'VITO_SSH_ERROR: Failed to compress with tar' && exit 1
fi

echo "Compression completed in $((SECONDS - START))s"

echo "Checking if archive was created..."

if ! test -f {!! escapeshellarg($zipPath) !!}; then
    echo 'VITO_SSH_ERROR: Archive was not created' && exit 1
fi

echo "Checking if archive is not empty..."

if ! test -s {!! escapeshellarg($zipPath) !!}; then
    echo 'VITO_SSH_ERROR: Archive is empty' && exit 1
fi

echo "Compression completed successfully!"