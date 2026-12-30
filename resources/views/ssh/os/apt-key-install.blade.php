@if ($installGpg ?? true)
command -v gpg > /dev/null || sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y gnupg < /dev/null
@else
command -v gpg > /dev/null || { echo 'VITO_APT_MSG|gpg is not installed, so Vito cannot check the signing key. Install gnupg and run the check again.'; echo VITO_SSH_ERROR; exit 1; }
@endif
KEY_HOME=$(mktemp -d)
chmod 700 "$KEY_HOME"
@foreach ($keyUrls as $keyUrl)
if curl -fsSL --proto '=https' --max-time 30 --max-filesize 1048576 {!! $keyUrl !!} -o "$KEY_HOME/k"; then gpg --homedir "$KEY_HOME" --batch --quiet --import "$KEY_HOME/k" > /dev/null 2>&1 || true; fi
@endforeach
VALID=$(gpg --homedir "$KEY_HOME" --batch --with-colons --list-keys 2>/dev/null | awk -F: -v now="$(date +%s)" -v accepted={!! $fingerprints !!} '
  BEGIN { n = split(accepted, list, " "); for (i = 1; i <= n; i++) ok[list[i]] = 1 }
  function flush() { if (fpr != "" && (fpr in ok) && live && signable) print fpr; fpr = ""; live = 0; signable = 0; primary = 0 }
  $1 == "pub" { flush(); primary = 1; live = ($2 != "e" && $2 != "r" && ($7 == "" || $7 + 0 > now + 0)); signable = (live && $12 ~ /s/); next }
  $1 == "fpr" && primary { fpr = $10; primary = 0; next }
  $1 == "sub" { primary = 0; if ($12 ~ /s/ && $2 != "e" && $2 != "r" && ($7 == "" || $7 + 0 > now + 0)) signable = 1; next }
  END { flush() }
' || true)
if [ -z "$VALID" ]; then
  rm -rf "$KEY_HOME"
  echo {!! $keyError !!}
  echo VITO_SSH_ERROR
  exit 1
fi
gpg --homedir "$KEY_HOME" --batch --export $VALID > "$KEY_HOME/keyring.gpg"
sudo install -D -m 644 "$KEY_HOME/keyring.gpg" {!! $keyring !!}.vito-new
sudo mv -f {!! $keyring !!}.vito-new {!! $keyring !!}
rm -rf "$KEY_HOME"
