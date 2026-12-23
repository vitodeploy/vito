if [ "$(sudo sha256sum {!! $file !!} | cut -d' ' -f1)" != {!! $hash !!} ]; then
  echo VITO_STALE
else
@if ($format === 'list' && $enabled)
  sudo sed -i -E '{!! $line !!}s/^[[:space:]]*#[[:space:]]*//' {!! $file !!}
@elseif ($format === 'list')
  sudo sed -i '{!! $line !!}s/^/# /' {!! $file !!}
@elseif ($enabledLine !== null)
  sudo sed -i '{!! $enabledLine !!}s/.*/Enabled: {!! $enabled ? 'yes' : 'no' !!}/' {!! $file !!}
@else
  sudo sed -i '{!! $endLine !!}a Enabled: no' {!! $file !!}
@endif
fi
@include('ssh.os.apt-repositories')
