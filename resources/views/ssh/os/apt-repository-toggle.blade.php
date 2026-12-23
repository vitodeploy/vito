if [ "$(sudo sha256sum {!! $file !!} | cut -d' ' -f1)" != {!! $hash !!} ]; then
  echo VITO_STALE
else
@if ($format === 'list' && $enabled)
  sudo sed -i -E '{!! $line !!}s/^[[:space:]]*#[[:space:]]*//' {!! $file !!}
@elseif ($format === 'list')
  sudo sed -i '{!! $line !!}s/^/# /' {!! $file !!}
@elseif ($enabledLine !== null)
  VITO_TMP=$(sudo mktemp {!! $file !!}.vito-XXXXXX) || { echo 'VITO_APT_MSG|Vito could not create a temporary file next to the repository file.'; echo VITO_SSH_ERROR; exit 1; }
  if ! sudo sh -c 'awk -v l="$1" '"'"'NR == l { print "Enabled: {!! $enabled ? 'yes' : 'no' !!}"; cont = 1; next } cont && /^[ \t]+[^ \t]/ { next } { cont = 0; print }'"'"' "$2" > "$3"' vito {!! $enabledLine !!} {!! $file !!} "$VITO_TMP"; then
    sudo rm -f "$VITO_TMP"
    echo 'VITO_APT_MSG|Vito could not rewrite the repository file.'
    echo VITO_SSH_ERROR
    exit 1
  fi
  sudo chmod --reference={!! $file !!} "$VITO_TMP" && sudo chown --reference={!! $file !!} "$VITO_TMP" && sudo mv -f "$VITO_TMP" {!! $file !!} || { sudo rm -f "$VITO_TMP"; echo 'VITO_APT_MSG|Vito could not replace the repository file.'; echo VITO_SSH_ERROR; exit 1; }
@else
  sudo sed -i '{!! $endLine !!}a Enabled: no' {!! $file !!}
@endif
fi
@include('ssh.os.apt-repositories')
