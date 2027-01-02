@php
    $basePath = $site->basePath();
    $currentPath = $basePath.'/current';
    $sourcePath = $basePath.'/source';
    $tmpPath = $basePath.'-tmp';
    $resources = collect($sharedResources)
        ->sortBy(fn ($resource) => substr_count($resource, '/'))
        ->map(function ($resource) use ($sourcePath) {
            $segments = explode('/', $resource);

            return [
                'name' => $resource,
                'source' => escapeshellarg($sourcePath.'/'.$resource),
                'target' => '"$RELEASE_PATH"/'.escapeshellarg($resource),
                'ancestors' => collect(array_slice($segments, 0, -1))->keys()->map(fn ($index) => implode('/', array_slice($segments, 0, $index + 1))),
            ];
        });
@endphp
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
SITE_PATH={!! escapeshellarg($basePath) !!}
SOURCE_PATH={!! escapeshellarg($sourcePath) !!}

@foreach ($resources as $resource)
@foreach ($resource['ancestors'] as $ancestor)
if { [ -e {!! $resource['source'] !!} ] || [ -L {!! $resource['source'] !!} ]; } && [ -L "$RELEASE_PATH"/{!! escapeshellarg($ancestor) !!} ]; then
    case "$(readlink "$RELEASE_PATH"/{!! escapeshellarg($ancestor) !!})" in
        "$SOURCE_PATH"/*) ;;
        *) printf '%s\n' {!! escapeshellarg('VITO_SSH_ERROR: '.$ancestor.' in the current release links outside the site, so the shared resource '.$resource['name'].' cannot be restored') !!} && exit 1 ;;
    esac
fi
@endforeach
@endforeach

@foreach ($resources as $resource)
@php
    $guard = $resource['ancestors']
        ->map(fn ($ancestor) => '[ ! -L "$RELEASE_PATH"/'.escapeshellarg($ancestor).' ]')
        ->prepend('{ [ -e '.$resource['source'].' ] || [ -L '.$resource['source'].' ]; }')
        ->implode(' && ');
@endphp
if {!! $guard !!}; then
    rm -rf {!! $resource['target'] !!}
    mkdir -p "$(dirname {!! $resource['target'] !!})"
    mv {!! $resource['source'] !!} {!! $resource['target'] !!}
    printf '%s\n' {!! escapeshellarg($resource['name'].' restored') !!}
fi
@endforeach

mapfile -d '' -t SHARED_LINKS < <(find "$RELEASE_PATH" -type l -printf '%d\t%p\0' | sort -z -n | cut -z -f2-)
for LINK in "${SHARED_LINKS[@]}"; do
    [ -L "$LINK" ] || continue
    TARGET=$(readlink "$LINK")
    case "$TARGET" in
        "$SOURCE_PATH"/*)
            if [ -e "$TARGET" ] || [ -L "$TARGET" ]; then
                rm -f "$LINK"
                mv "$TARGET" "$LINK"
                printf '%s restored\n' "${LINK#"$RELEASE_PATH"/}"
            elif [ "${TARGET#"$SOURCE_PATH"/}" = "${LINK#"$RELEASE_PATH"/}" ]; then
                rm -f "$LINK"
            fi
            ;;
    esac
done

mapfile -d '' -t LINKS < <(find "$RELEASE_PATH" -type l -print0)
for LINK in "${LINKS[@]}"; do
    TARGET=$(readlink "$LINK")
    case "$TARGET" in
        "$SOURCE_PATH"/*) ln -sfn -- "$SITE_PATH/${TARGET#"$SOURCE_PATH"/}" "$LINK" || printf 'Warning: could not update the link %s\n' "$LINK" ;;
        "$SITE_PATH"/current/*) ln -sfn -- "$SITE_PATH/${TARGET#"$SITE_PATH"/current/}" "$LINK" || printf 'Warning: could not update the link %s\n' "$LINK" ;;
        "$SITE_PATH"/releases/*/*) ln -sfn -- "$SITE_PATH/${TARGET#"$SITE_PATH"/releases/*/}" "$LINK" || printf 'Warning: could not update the link %s\n' "$LINK" ;;
    esac
done

rm -f "$RELEASE_PATH"/.vito-assets "$RELEASE_PATH"/bootstrap/cache/*.php

if [ "$RELEASE_PATH" != {!! escapeshellarg($tmpPath) !!} ]; then
    mv "$RELEASE_PATH" {!! escapeshellarg($tmpPath) !!}
fi

rm -rf {!! escapeshellarg($basePath) !!}
mv {!! escapeshellarg($tmpPath) !!} {!! escapeshellarg($basePath) !!}

cd {!! escapeshellarg($basePath) !!}
if ! git stash; then
    printf '%s\n' 'Could not stash local changes; the site keeps them.'
fi
