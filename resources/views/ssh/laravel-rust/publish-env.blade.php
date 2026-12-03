mv --no-clobber -- {!! escapeshellarg($temporary) !!} {!! escapeshellarg($path) !!}
rm -f -- {!! escapeshellarg($temporary) !!}
