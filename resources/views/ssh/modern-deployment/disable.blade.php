@php($tmpPath = $site->basePath() . '-tmp')

LAST_RELEASE_PATH=$(readlink {{ $site->basePath() . '/current' }})

mv $LAST_RELEASE_PATH {{ $tmpPath }}

SOURCE_PATH={!! escapeshellarg($site->basePath().'/source') !!}
mapfile -t SHARED_LINKS < <(find {!! escapeshellarg($tmpPath) !!} -type l | awk -F/ '{ print NF "\t" $0 }' | sort -n | cut -f2-)
for LINK in "${SHARED_LINKS[@]}"; do
    TARGET=$(readlink "$LINK")
    case "$TARGET" in
        "$SOURCE_PATH"/*)
            if [ -L "$LINK" ] && { [ -e "$TARGET" ] || [ -L "$TARGET" ]; }; then
                rm -f "$LINK"
                mv "$TARGET" "$LINK"
            fi
            ;;
    esac
done

@if (count($sharedResources) > 0)
    @foreach (collect($sharedResources)->sortBy(fn ($resource) => substr_count($resource, '/')) as $resource)
        if [ -e {!! escapeshellarg($site->basePath().'/source/'.$resource) !!} ] || [ -L {!! escapeshellarg($site->basePath().'/source/'.$resource) !!} ]; then
            rm -rf {!! escapeshellarg($tmpPath.'/'.$resource) !!}
            mv {!! escapeshellarg($site->basePath().'/source/'.$resource) !!} {!! escapeshellarg($tmpPath.'/'.$resource) !!}
        elif [ -L {!! escapeshellarg($tmpPath.'/'.$resource) !!} ]; then
            unlink {!! escapeshellarg($tmpPath.'/'.$resource) !!}
        fi
    @endforeach
@endif

rm -rf {{ $site->basePath() }}
mv {{ $tmpPath }} {{ $site->basePath() }}

cd {{ $site->basePath() }}
git stash
git clean -f
