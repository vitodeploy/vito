@include('ssh.services.php.graceful-fpm', ['version' => $version])

sudo systemctl reload {!! escapeshellarg('php'.$version.'-fpm') !!}

printf '%s\n' {!! escapeshellarg('PHP '.$version.' FPM reloaded') !!}
