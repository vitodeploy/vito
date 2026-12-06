@php
    $tmpPath = $site->basePath().'-tmp';
@endphp

LAST_RELEASE_PATH=$(readlink {{ $site->basePath() . '/current' }})

mv $LAST_RELEASE_PATH {{ $tmpPath }}

@foreach (collect($sharedResources)->sortBy(fn ($resource) => substr_count($resource, '/')) as $resource)
@php
    $source = escapeshellarg($site->basePath().'/source/'.$resource);
    $guard = collect(explode('/', $resource))
        ->slice(0, -1)
        ->map(fn ($segment, $index) => '[ ! -L '.escapeshellarg($tmpPath.'/'.implode('/', array_slice(explode('/', $resource), 0, $index + 1))).' ]')
        ->prepend('{ [ -e '.$source.' ] || [ -L '.$source.' ]; }')
        ->implode(' && ');
@endphp
if {!! $guard !!}; then
    rm -rf {!! escapeshellarg($tmpPath.'/'.$resource) !!}
    mkdir -p {!! escapeshellarg(dirname($tmpPath.'/'.$resource)) !!}
    mv {!! $source !!} {!! escapeshellarg($tmpPath.'/'.$resource) !!}
fi
@endforeach

SOURCE_PATH={!! escapeshellarg($site->basePath().'/source') !!}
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
