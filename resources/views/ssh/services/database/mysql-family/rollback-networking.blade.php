if [ "$(sudo cat {{ $dropIn }}.vito.attempt 2>/dev/null)" = '{{ $attempt }}' ]; then
    if sudo test -f {{ $dropIn }}.vito.bak; then
        sudo cp {{ $dropIn }}.vito.bak {{ $dropIn }}
    else
        sudo rm -f {{ $dropIn }}
    fi
fi
