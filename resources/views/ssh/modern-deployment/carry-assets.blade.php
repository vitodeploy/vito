{{-- Carries the built frontend assets of the retained releases into the new release, so pages still open on an old release keep finding their hashed chunks. --}}
@php($assetPath = 'public/build')
NEW_ASSETS={!! escapeshellarg($releasePath.'/'.$assetPath) !!}
@foreach ($previousPaths as $previousPath)
@php($previousAssets = $previousPath.'/'.$assetPath)
@php($reference = $previousPath.'/.git/HEAD')
if [ -d {!! escapeshellarg($previousAssets) !!} ]; then
    # Only what this release built itself: files carried into it earlier are older than its clone and come from the releases before it.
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
