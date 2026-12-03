if [ -f {!! escapeshellarg($path) !!} ]; then
    echo exists
fi
