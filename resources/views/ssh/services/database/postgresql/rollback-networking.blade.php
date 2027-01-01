if [ "$(sudo cat {{ $conf }}.vito.attempt 2>/dev/null)" = '{{ $attempt }}' ]; then
    sudo cp {{ $conf }}.vito.bak {{ $conf }}
    sudo cp {{ $hba }}.vito.bak {{ $hba }}

    if sudo test -f {{ $dropIn }}.vito.bak; then
        sudo cp {{ $dropIn }}.vito.bak {{ $dropIn }}
    else
        sudo rm -f {{ $dropIn }}
    fi
fi
