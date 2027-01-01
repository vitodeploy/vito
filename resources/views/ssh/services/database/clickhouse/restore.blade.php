@php
    $file = '/var/lib/clickhouse/backups/vito-'.md5($path).'.tar.gz';
    $target = \App\Support\Sql::clickhouseIdentifier($database);
    $drop = "DROP DATABASE IF EXISTS {$target} SYNC SETTINGS max_table_size_to_drop=0, max_partition_size_to_drop=0";
    $restore = "RESTORE DATABASE vito AS {$target} FROM File('{$file}')";
@endphp
if ! sudo install -d -m 750 -o clickhouse -g clickhouse /var/lib/clickhouse/backups \
    || ! sudo mv {!! escapeshellarg($path) !!} {{ $file }} \
    || ! sudo chown clickhouse:clickhouse {{ $file }} \
    || ! sudo tar -tzf {{ $file }} > /dev/null \
    || ! echo {{ base64_encode($drop) }} | base64 -d | sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml \
    || ! echo {{ base64_encode($restore) }} | base64 -d | sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml; then
    sudo rm -f {{ $file }}
    echo 'VITO_SSH_ERROR' && exit 1
fi

sudo rm -f {{ $file }}
