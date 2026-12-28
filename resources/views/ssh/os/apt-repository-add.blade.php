if sudo test -e {!! $file !!}; then
  echo {!! $exists !!}
  echo VITO_SSH_ERROR
  exit 1
fi
@if ($keyUrl !== null)
TMP=$(mktemp)
trap 'rm -f "$TMP"' EXIT
sudo install -dm 755 /etc/apt/keyrings
curl -fsSL --proto '=https' --max-time 30 --max-filesize 1048576 {!! $keyUrl !!} -o "$TMP" || { echo 'VITO_APT_MSG|could not download signing key'; echo VITO_SSH_ERROR; exit 1; }
if grep -q 'BEGIN PGP PUBLIC KEY BLOCK' "$TMP"; then
  sudo gpg --batch --yes --dearmor -o {!! $keyring !!} "$TMP"
else
  sudo install -m 644 "$TMP" {!! $keyring !!}
fi
@endif
printf '%s\n' {!! $content !!} | sudo tee {!! $file !!} > /dev/null
sudo chmod 644 {!! $file !!}
@include('ssh.os.apt-repositories')
