curl -k -u {!! escapeshellarg($auth) !!} {!! escapeshellarg($url) !!} -Q {!! escapeshellarg('rm "'.addcslashes($src, '"\\').'"') !!}
