curl {!! $flags !!}-u {!! escapeshellarg($auth) !!} {!! escapeshellarg($url) !!} -Q {!! escapeshellarg('DELE '.$src) !!}
