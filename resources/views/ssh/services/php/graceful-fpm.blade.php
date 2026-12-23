if ! sudo grep -Eq '^\s*process_control_timeout\s*=' {!! escapeshellarg('/etc/php/'.$version.'/fpm/php-fpm.conf') !!}; then
    sudo sed -i '/^\[global\]/a process_control_timeout = 10s' {!! escapeshellarg('/etc/php/'.$version.'/fpm/php-fpm.conf') !!}
fi
