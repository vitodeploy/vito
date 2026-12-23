if [ "$(sudo sha256sum {!! $file !!} | cut -d' ' -f1)" != {!! $hash !!} ]; then
  echo VITO_STALE
else
@include('ssh.os.apt-entry-delete')
@if ($keyring !== null)
  if ! sudo grep -qsF {!! $keyring !!} /etc/apt/sources.list /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources; then sudo rm -f {!! $keyring !!}; fi
@endif
fi
@include('ssh.os.apt-repositories')
