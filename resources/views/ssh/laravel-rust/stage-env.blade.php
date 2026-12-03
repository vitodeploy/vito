umask 077
test ! -L {!! escapeshellarg($path) !!}
touch -- {!! escapeshellarg($path) !!}
chmod 600 -- {!! escapeshellarg($path) !!}
