sed 's/^/identity: /' ~/.ssh/id_rsa.pub 2>/dev/null || true
echo
sed 's/^/authorized: /' ~/.ssh/authorized_keys
echo
for VITO_USER in {!! implode(' ', array_map('escapeshellarg', $users)) !!}; do
    if id -u "$VITO_USER" >/dev/null 2>&1; then
        echo "user: $VITO_USER"
    fi
done
