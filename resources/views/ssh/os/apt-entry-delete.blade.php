  sudo sed -i '{!! $line !!},{!! $endLine !!}d' {!! $file !!}
@if ($deleteWhenEmpty && $format === 'list')
  if ! sudo grep -qE '^[[:space:]]*#?[[:space:]]*deb(-src)?[[:space:]]' {!! $file !!}; then sudo rm -f {!! $file !!}; fi
@elseif ($deleteWhenEmpty)
  if ! sudo grep -qvE '^[[:space:]]*(#|$)' {!! $file !!}; then sudo rm -f {!! $file !!}; fi
@endif
