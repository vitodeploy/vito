@php($basePath = $site->basePath())
@php($currentPath = $basePath.'/current')
@php($sourcePath = $basePath.'/source')
@php($tmpPath = $basePath.'-tmp')

if [ -L {!! escapeshellarg($currentPath) !!} ] && [ -d {!! escapeshellarg($currentPath) !!} ]; then
    RELEASE_PATH=$(readlink -f {!! escapeshellarg($currentPath) !!})
    if [ -e {!! escapeshellarg($tmpPath) !!} ] || [ -L {!! escapeshellarg($tmpPath) !!} ]; then
        printf '%s\n' {!! escapeshellarg('VITO_SSH_ERROR: '.$tmpPath.' already exists. Move it out of the way and try again.') !!}
        exit 1
    fi
elif [ -d {!! escapeshellarg($tmpPath) !!} ]; then
    RELEASE_PATH={!! escapeshellarg($tmpPath) !!}
    printf '%s\n' {!! escapeshellarg('Resuming an interrupted disable from '.$tmpPath) !!}
else
    printf '%s\n' {!! escapeshellarg('VITO_SSH_ERROR: '.$currentPath.' does not point to a release.') !!}
    exit 1
fi

@foreach ($sharedResources as $resource)
if [ -L "$RELEASE_PATH"/{!! escapeshellarg($resource) !!} ] && [ ! -e "$RELEASE_PATH"/{!! escapeshellarg($resource) !!} ]; then
    rm -f "$RELEASE_PATH"/{!! escapeshellarg($resource) !!}
fi
if [ -e {!! escapeshellarg($sourcePath.'/'.$resource) !!} ] || [ -L {!! escapeshellarg($sourcePath.'/'.$resource) !!} ]; then
    rm -rf "$RELEASE_PATH"/{!! escapeshellarg($resource) !!}
    mkdir -p "$(dirname "$RELEASE_PATH"/{!! escapeshellarg($resource) !!})"
    mv {!! escapeshellarg($sourcePath.'/'.$resource) !!} "$RELEASE_PATH"/{!! escapeshellarg($resource) !!}
    printf '%s\n' {!! escapeshellarg($resource.' restored') !!}
fi
@endforeach

if [ "$RELEASE_PATH" != {!! escapeshellarg($tmpPath) !!} ]; then
    mv "$RELEASE_PATH" {!! escapeshellarg($tmpPath) !!}
fi

rm -rf {!! escapeshellarg($basePath) !!}
mv {!! escapeshellarg($tmpPath) !!} {!! escapeshellarg($basePath) !!}

cd {!! escapeshellarg($basePath) !!}
if ! git stash; then
    printf '%s\n' 'Could not stash local changes; the site keeps them.'
fi
