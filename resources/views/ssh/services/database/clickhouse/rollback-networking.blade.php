if sudo test -s {{ $dropIn }}.vito.bak; then
    sudo cp {{ $dropIn }}.vito.bak {{ $dropIn }}
elif sudo test -f {{ $dropIn }}.vito.bak; then
    sudo rm -f {{ $dropIn }}
fi
