@php
    $file = '/var/lib/clickhouse/backups/vito-'.md5($path).'.tar.gz';
    $sql = 'BACKUP DATABASE '.\App\Support\Sql::clickhouseIdentifier($database)." AS vito TO File('{$file}')";
@endphp
sudo rm -f {{ $file }}

if ! echo {{ base64_encode($sql) }} | base64 -d | sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml \
    || ! sudo mv {{ $file }} {!! escapeshellarg($path) !!} \
    || ! sudo chown "$(id -un):$(id -gn)" {!! escapeshellarg($path) !!}; then
    sudo rm -f {{ $file }} {!! escapeshellarg($path) !!}
    echo 'VITO_SSH_ERROR' && exit 1
fi
