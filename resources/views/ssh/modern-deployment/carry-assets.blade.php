@php($assetPath = 'public/build')
@php($listPath = '.vito-assets')
NEW_ASSETS={!! escapeshellarg($releasePath.'/'.$assetPath) !!}
if [ -d "$NEW_ASSETS" ]; then
    (cd "$NEW_ASSETS" && find . '(' -type f -o -type l ')' ! -path ./manifest.json ! -path ./.vite/manifest.json -print0) > {!! escapeshellarg($releasePath.'/'.$listPath) !!}
else
    : > {!! escapeshellarg($releasePath.'/'.$listPath) !!}
fi
@foreach ($previousPaths as $previousPath)
@php($previousAssets = $previousPath.'/'.$assetPath)
@php($previousList = $previousPath.'/'.$listPath)
if [ -d {!! escapeshellarg($previousAssets) !!} ]; then
    mkdir -p "$NEW_ASSETS"
    if [ -f {!! escapeshellarg($previousList) !!} ]; then
        rsync -a --ignore-existing --ignore-missing-args --from0 --files-from={!! escapeshellarg($previousList) !!} {!! escapeshellarg($previousAssets.'/') !!} "$NEW_ASSETS"/
    else
        rsync -a --ignore-existing --exclude=/manifest.json --exclude=/.vite/manifest.json {!! escapeshellarg($previousAssets.'/') !!} "$NEW_ASSETS"/
    fi
    printf '%s\n' {!! escapeshellarg('Assets of release '.basename($previousPath).' carried over') !!}
fi
@endforeach
