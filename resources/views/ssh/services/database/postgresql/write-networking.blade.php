@if ($open)
sudo cp {{ $conf }} {{ $conf }}.vito.bak.tmp
sudo mv {{ $conf }}.vito.bak.tmp {{ $conf }}.vito.bak

sudo cp {{ $hba }} {{ $hba }}.vito.bak.tmp
sudo mv {{ $hba }}.vito.bak.tmp {{ $hba }}.vito.bak

if sudo test -f {{ $dropIn }}; then
    sudo cp {{ $dropIn }} {{ $dropIn }}.vito.bak.tmp
    sudo mv {{ $dropIn }}.vito.bak.tmp {{ $dropIn }}.vito.bak
else
    sudo rm -f {{ $dropIn }}.vito.bak
fi

printf '%s\n' '{{ $attempt }}' | sudo tee {{ $conf }}.vito.attempt > /dev/null

@else
sudo rm -f {{ $conf }}.vito.attempt

@endif
sudo grep -Eq '^[[:space:]]*include_dir[[:space:]]*=' {{ $conf }} || printf "\ninclude_dir = 'conf.d'\n" | sudo tee -a {{ $conf }} > /dev/null

sudo mkdir -p {{ $directory }}

printf "listen_addresses = '%s'\n" '{{ $address }}' | sudo tee {{ $dropIn }} > /dev/null

sudo sed -i '/^# BEGIN VITO NETWORKING$/,/^# END VITO NETWORKING$/d' {{ $hba }}
@if ($open)

[ -n "$(sudo tail -c1 {{ $hba }})" ] && printf '\n' | sudo tee -a {{ $hba }} > /dev/null || true

printf '# BEGIN VITO NETWORKING\nhost all postgres 0.0.0.0/0 reject\nhost all all 0.0.0.0/0 scram-sha-256\nhost all postgres ::/0 reject\nhost all all ::/0 scram-sha-256\n# END VITO NETWORKING\n' | sudo tee -a {{ $hba }} > /dev/null
@endif
