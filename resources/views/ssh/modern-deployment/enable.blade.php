@php($tmpPath = $site->basePath() . '-tmp')

mv {{ $site->basePath() }} {{ $tmpPath }}

mkdir -p {{ $site->basePath() }}/releases

mv {{ $tmpPath }} {{ $site->basePath() }}/source

rsync -a {{ $site->basePath() }}/source/ {{ $site->basePath() }}/releases/initial

SITE_PATH={!! escapeshellarg($site->basePath()) !!}
mapfile -d '' -t LINKS < <(find "$SITE_PATH"/releases/initial -type l -print0)
for LINK in "${LINKS[@]}"; do
    TARGET=$(readlink "$LINK")
    case "$TARGET" in
        "$SITE_PATH"/*) ln -sfn -- "$SITE_PATH/releases/initial/${TARGET#"$SITE_PATH"/}" "$LINK" || printf 'Warning: could not update the link %s\n' "$LINK" ;;
    esac
done

mapfile -d '' -t LINKS < <(find "$SITE_PATH"/source -type l -print0)
for LINK in "${LINKS[@]}"; do
    TARGET=$(readlink "$LINK")
    case "$TARGET" in
@foreach ($sharedResources as $resource)
        "$SITE_PATH"/{!! escapeshellarg($resource) !!} | "$SITE_PATH"/{!! escapeshellarg($resource) !!}/*) ln -sfn -- "$SITE_PATH/source/${TARGET#"$SITE_PATH"/}" "$LINK" || printf 'Warning: could not update the link %s\n' "$LINK" ;;
@endforeach
    esac
done

@if (count($sharedResources) > 0)
    @foreach ($sharedResources as $resource)
        rm -rf {!! escapeshellarg($site->basePath().'/releases/initial/'.$resource) !!}
        ln -sfn {!! escapeshellarg($site->basePath().'/source/'.$resource) !!} {!! escapeshellarg($site->basePath().'/releases/initial/'.$resource) !!}
        echo {!! escapeshellarg($resource.' linked') !!}
    @endforeach
@endif

rm -f {!! escapeshellarg($site->basePath().'/releases/initial/bootstrap/cache') !!}/*.php

ln -sfn {{ $site->basePath() }}/releases/initial {{ $site->basePath() }}/current
echo "Version initial activated! 🎉"
