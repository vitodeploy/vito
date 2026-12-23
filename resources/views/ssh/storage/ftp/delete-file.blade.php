curl {!! $flags !!}--connect-timeout 30 -u {!! escapeshellarg($auth) !!} {!! escapeshellarg($url) !!} -Q {!! escapeshellarg('DELE '.$src) !!}
