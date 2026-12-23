curl {!! $flags !!}--ftp-create-dirs -T {!! escapeshellarg($src) !!} -u {!! escapeshellarg($auth) !!} {!! escapeshellarg($url) !!}
