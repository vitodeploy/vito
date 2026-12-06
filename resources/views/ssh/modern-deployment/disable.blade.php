@php($tmpPath = $site->basePath() . '-tmp')

LAST_RELEASE_PATH=$(readlink {{ $site->basePath() . '/current' }})

mv $LAST_RELEASE_PATH {{ $tmpPath }}

@if (count($sharedResources) > 0)
    @foreach ($sharedResources as $resource)
        if [ -L {!! escapeshellarg($tmpPath.'/'.$resource) !!} ]; then
            unlink {!! escapeshellarg($tmpPath.'/'.$resource) !!}
        fi
        if [ -e {!! escapeshellarg($site->basePath().'/source/'.$resource) !!} ] && [ ! -e {!! escapeshellarg($tmpPath.'/'.$resource) !!} ]; then
            mv {!! escapeshellarg($site->basePath().'/source/'.$resource) !!} {!! escapeshellarg($tmpPath.'/'.$resource) !!}
        fi
    @endforeach
@endif

rm -rf {{ $site->basePath() }}
mv {{ $tmpPath }} {{ $site->basePath() }}

cd {{ $site->basePath() }}
git stash
git clean -f
