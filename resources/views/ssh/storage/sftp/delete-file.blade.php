curl -k -I --connect-timeout 30 -u {!! escapeshellarg($auth) !!} {!! escapeshellarg($url) !!} -Q {!! escapeshellarg('rm "'.addcslashes($src, '"\\').'"') !!}
