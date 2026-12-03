mkdir -p {!! escapeshellarg($path.'/releases/initial') !!}
rsync -a --exclude=/.env --exclude=/storage {!! escapeshellarg($path.'/source/') !!} {!! escapeshellarg($path.'/releases/initial/') !!}
ln -sfn {!! escapeshellarg($path.'/source/.env') !!} {!! escapeshellarg($path.'/releases/initial/.env') !!}
ln -sfn {!! escapeshellarg($path.'/source/storage') !!} {!! escapeshellarg($path.'/releases/initial/storage') !!}
ln -sfn {!! escapeshellarg($path.'/releases/initial') !!} {!! escapeshellarg($path.'/current') !!}
