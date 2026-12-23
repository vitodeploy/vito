if [ "$(sudo sha256sum {!! $file !!} | cut -d' ' -f1)" != {!! $hash !!} ]; then
  echo VITO_STALE
else
@if ($format === 'list' && $enabled)
  sudo sed -i -E '{!! $line !!}s/^[[:space:]]*#[[:space:]]*//' {!! $file !!}
@elseif ($format === 'list')
  sudo sed -i '{!! $line !!}s/^/# /' {!! $file !!}
@elseif ($enabledLine !== null)
  VITO_TOGGLED=$(sudo awk -v l={!! $enabledLine !!} 'NR == l { print "Enabled: {!! $enabled ? 'yes' : 'no' !!}"; cont = 1; next } cont && /^[ \t]+[^ \t]/ { next } { cont = 0; print }' {!! $file !!}) && printf '%s\n' "$VITO_TOGGLED" | sudo tee {!! $file !!} > /dev/null
@else
  sudo sed -i '{!! $endLine !!}a Enabled: no' {!! $file !!}
@endif
fi
@include('ssh.os.apt-repositories')
