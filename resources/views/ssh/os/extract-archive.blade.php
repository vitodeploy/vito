echo 'Starting archive extraction...'
echo 'Archive path: {{ $backupPath }}'
echo 'Extract path: {{ $restorePath }}'
echo 'Owner: {{ $owner }}'
echo 'Permissions: {{ $permissions ?? '755' }}'

if ! test -f '{{ $backupPath }}'; then
    echo 'VITO_SSH_ERROR: Archive does not exist' && exit 1
fi

DEST_DIR=$(dirname '{{ $restorePath }}')
echo "Destination directory: $DEST_DIR"
if ! sudo test -d "$DEST_DIR"; then
    echo "Creating destination directory..."
    sudo mkdir -p "$DEST_DIR"
fi

SWAP_PENDING=
TEMP_DIR=$(sudo mktemp -d "$(dirname '{{ $backupPath }}')/.vito-restore.XXXXXX")
trap 'if [ -z "$SWAP_PENDING" ]; then sudo rm -rf --one-file-system "$TEMP_DIR" || true; fi' EXIT
echo "Temporary extraction directory: $TEMP_DIR"
sudo mkdir "$TEMP_DIR/new"

echo "Archive exists, extracting..."
if ! sudo tar -xzf '{{ $backupPath }}' -C "$TEMP_DIR/new"; then
    echo 'VITO_SSH_ERROR: Failed to extract archive' && exit 1
fi

echo "Extraction successful, checking extracted structure..."

if [ "$(sudo ls -A "$TEMP_DIR/new" | wc -l)" -ne 1 ]; then
    echo 'VITO_SSH_ERROR: Archive must contain exactly one top-level item' && exit 1
fi

SINGLE_ITEM=$(sudo ls -A "$TEMP_DIR/new")
RESTORED="$TEMP_DIR/new/$SINGLE_ITEM"
echo "Extracted item: $SINGLE_ITEM"

echo "Setting owner and permissions..."
if ! sudo chown -R -- '{{ $owner }}' "$RESTORED"; then
    echo 'VITO_SSH_ERROR: Failed to set owner' && exit 1
fi

if ! sudo test -L "$RESTORED" && ! sudo chmod '{{ $permissions ?? '755' }}' "$RESTORED"; then
    echo 'VITO_SSH_ERROR: Failed to set permissions' && exit 1
fi

echo "Moving extracted item to exact restore path..."
if sudo test -e '{{ $restorePath }}' || sudo test -L '{{ $restorePath }}'; then
    SWAP_PENDING=1
    if ! sudo mv -T '{{ $restorePath }}' "$TEMP_DIR/old"; then
        if sudo test -e "$TEMP_DIR/old" || sudo test -L "$TEMP_DIR/old"; then
            echo "VITO_SSH_ERROR: Failed to move existing restore path aside, the previous content may be kept at $TEMP_DIR/old" && exit 1
        fi
        SWAP_PENDING=
        echo 'VITO_SSH_ERROR: Failed to move existing restore path aside' && exit 1
    fi
fi

if ! sudo mv -T "$RESTORED" '{{ $restorePath }}'; then
    if [ -n "$SWAP_PENDING" ] && sudo mv -T "$TEMP_DIR/old" '{{ $restorePath }}'; then
        SWAP_PENDING=
    fi
    if [ -n "$SWAP_PENDING" ]; then
        echo "VITO_SSH_ERROR: Failed to move to exact restore path, the previous content was kept at $TEMP_DIR/old" && exit 1
    fi
    echo 'VITO_SSH_ERROR: Failed to move to exact restore path' && exit 1
fi
SWAP_PENDING=

echo 'Archive extraction completed successfully!'
echo 'Extracted to: {{ $restorePath }}'
