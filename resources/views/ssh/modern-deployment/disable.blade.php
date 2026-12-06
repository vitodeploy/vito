@php
    $tmpPath = $site->basePath().'-tmp';
    $resources = collect($sharedResources)
        ->sortBy(fn ($resource) => substr_count($resource, '/'))
        ->map(function ($resource) use ($site, $tmpPath) {
            $segments = explode('/', $resource);

            return [
                'name' => $resource,
                'source' => escapeshellarg($site->basePath().'/source/'.$resource),
                'target' => escapeshellarg($tmpPath.'/'.$resource),
                'ancestors' => collect(array_slice($segments, 0, -1))->keys()->map(fn ($index) => implode('/', array_slice($segments, 0, $index + 1))),
            ];
        });
@endphp
LAST_RELEASE_PATH=$(readlink {{ $site->basePath() . '/current' }})
SOURCE_PATH={!! escapeshellarg($site->basePath().'/source') !!}

@foreach ($resources as $resource)
@foreach ($resource['ancestors'] as $ancestor)
if { [ -e {!! $resource['source'] !!} ] || [ -L {!! $resource['source'] !!} ]; } && [ -L "$LAST_RELEASE_PATH"/{!! escapeshellarg($ancestor) !!} ]; then
    case "$(readlink "$LAST_RELEASE_PATH"/{!! escapeshellarg($ancestor) !!})" in
        "$SOURCE_PATH"/*) ;;
        *) echo {!! escapeshellarg('VITO_SSH_ERROR: '.$ancestor.' in the current release links outside the site, so the shared resource '.$resource['name'].' cannot be restored') !!} && exit 1 ;;
    esac
fi
@endforeach
@endforeach

mv $LAST_RELEASE_PATH {{ $tmpPath }}

@foreach ($resources as $resource)
@php
    $guard = $resource['ancestors']
        ->map(fn ($ancestor) => '[ ! -L '.escapeshellarg($tmpPath.'/'.$ancestor).' ]')
        ->prepend('{ [ -e '.$resource['source'].' ] || [ -L '.$resource['source'].' ]; }')
        ->implode(' && ');
@endphp
if {!! $guard !!}; then
    rm -rf {!! $resource['target'] !!}
    mkdir -p {!! escapeshellarg(dirname($tmpPath.'/'.$resource['name'])) !!}
    mv {!! $resource['source'] !!} {!! $resource['target'] !!}
fi
@endforeach

mapfile -d '' -t SHARED_LINKS < <(find {!! escapeshellarg($tmpPath) !!} -type l -printf '%d\t%p\0' | sort -z -n | cut -z -f2-)
for LINK in "${SHARED_LINKS[@]}"; do
    [ -L "$LINK" ] || continue
    TARGET=$(readlink "$LINK")
    case "$TARGET" in
        "$SOURCE_PATH"/*)
            rm -f "$LINK"
            if [ -e "$TARGET" ] || [ -L "$TARGET" ]; then
                mv "$TARGET" "$LINK"
            fi
            ;;
    esac
done

rm -rf {{ $site->basePath() }}
mv {{ $tmpPath }} {{ $site->basePath() }}

cd {{ $site->basePath() }}
git stash
git clean -f
