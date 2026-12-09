@php($sourcePath = $site->basePath().'/source')
@foreach ($sharedResources as $resource)
@php($shared = $sourcePath.'/'.$resource)
@php($linked = $releasePath.'/'.$resource)
if [ ! -e {!! escapeshellarg($shared) !!} ] && [ ! -L {!! escapeshellarg($shared) !!} ]; then
    if [ -e {!! escapeshellarg($linked) !!} ] && [ ! -L {!! escapeshellarg($linked) !!} ]; then
        mkdir -p {!! escapeshellarg(dirname($shared)) !!}
        mv {!! escapeshellarg($linked) !!} {!! escapeshellarg($shared) !!}
        printf '%s\n' {!! escapeshellarg($resource.' moved from the release to the shared resources') !!}
    else
        printf '%s\n' {!! escapeshellarg('Warning: '.$shared.' does not exist yet') !!}
    fi
fi
mkdir -p {!! escapeshellarg(dirname($linked)) !!}
rm -rf {!! escapeshellarg($linked) !!}
ln -sfn {!! escapeshellarg($shared) !!} {!! escapeshellarg($linked) !!}
printf '%s\n' {!! escapeshellarg($resource.' linked') !!}
@endforeach
