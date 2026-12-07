if ! sudo grep -qE '^\s*process_control_timeout\s*=' {!! escapeshellarg($config) !!}; then
    sudo sed -i '/^\[global\]/a process_control_timeout = 30s' {!! escapeshellarg($config) !!}
fi

if ! sudo systemctl reload {!! escapeshellarg($unit) !!}; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
