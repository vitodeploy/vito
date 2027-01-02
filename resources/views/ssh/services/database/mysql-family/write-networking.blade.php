sudo mkdir -p {{ $directory }}

@if ($enable)
if sudo test -f {{ $dropIn }}; then
    sudo cp {{ $dropIn }} {{ $dropIn }}.vito.bak.tmp
    sudo mv {{ $dropIn }}.vito.bak.tmp {{ $dropIn }}.vito.bak
else
    sudo rm -f {{ $dropIn }}.vito.bak
fi

printf '%s\n' '{{ $attempt }}' | sudo tee {{ $dropIn }}.vito.attempt > /dev/null

@else
sudo rm -f {{ $dropIn }}.vito.attempt

@endif
printf '[mysqld]\nbind-address = %s\n' '{{ $address }}' | sudo tee {{ $dropIn }} > /dev/null
@if ($managesXPlugin)

printf 'loose-mysqlx-bind-address = %s\n' '{{ $xAddress ?? $address }}' | sudo tee -a {{ $dropIn }} > /dev/null
@endif
