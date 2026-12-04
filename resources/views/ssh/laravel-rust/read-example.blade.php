head -c {{ (int) $limit + 1 }} -- {!! escapeshellarg($path) !!}
