cd {{ $site->basePath() }}/source
git stash
git clean -f
git pull origin {!! filled($site->branch) ? escapeshellarg($site->branch) : '' !!}

@if (count($sharedResources) > 0)
    @foreach ($sharedResources as $resource)
        rm -rf {!! escapeshellarg($releasePath.'/'.$resource) !!}
        ln -sfn {!! escapeshellarg($site->basePath().'/source/'.$resource) !!} {!! escapeshellarg($releasePath.'/'.$resource) !!}
        echo {!! escapeshellarg($resource.' linked') !!}
    @endforeach
@endif

