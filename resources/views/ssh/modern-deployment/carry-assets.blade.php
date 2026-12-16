@php($assetPath = 'public/build')
NEW_ASSETS={!! escapeshellarg($releasePath.'/'.$assetPath) !!}
@foreach ($previousPaths as $previousPath)
@php($previousAssets = $previousPath.'/'.$assetPath)
@php($reference = $previousPath.'/.git/HEAD')
if [ -d {!! escapeshellarg($previousAssets) !!} ]; then
    if [ -e {!! escapeshellarg($reference) !!} ]; then
        NEWER=(-newer {!! escapeshellarg($reference) !!})
    else
        NEWER=()
    fi
    mkdir -p "$NEW_ASSETS"
    (cd {!! escapeshellarg($previousAssets) !!} && find . -type f "${NEWER[@]}" -print0) | rsync -a --ignore-existing --from0 --files-from=- {!! escapeshellarg($previousAssets.'/') !!} "$NEW_ASSETS"/
    printf '%s\n' {!! escapeshellarg('Assets of release '.basename($previousPath).' carried over') !!}
fi
@endforeach
