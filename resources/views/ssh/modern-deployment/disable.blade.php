@php($tmpPath = $site->basePath() . '-tmp')

LAST_RELEASE_PATH=$(readlink {{ $site->basePath() . '/current' }})

mv $LAST_RELEASE_PATH {{ $tmpPath }}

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
