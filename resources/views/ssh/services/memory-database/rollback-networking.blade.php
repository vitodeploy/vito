if [ "$(sudo cat {{ $conf }}.vito.attempt 2>/dev/null)" = '{{ $attempt }}' ]; then
    sudo cp {{ $conf }}.vito.bak {{ $conf }}

    if sudo test -f {{ $include }}.vito.bak; then
        sudo cp {{ $include }}.vito.bak {{ $include }}
    else
        sudo rm -f {{ $include }}
    fi
fi
