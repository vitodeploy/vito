@foreach ($site->modernDeploymentSharedResources() as $resource)
mkdir -p {!! escapeshellarg(dirname($releasePath.'/'.$resource)) !!}
rm -rf {!! escapeshellarg($releasePath.'/'.$resource) !!}
ln -sfn {!! escapeshellarg($site->basePath().'/source/'.$resource) !!} {!! escapeshellarg($releasePath.'/'.$resource) !!}
printf '%s\n' {!! escapeshellarg($resource.' linked') !!}
@endforeach
