if ! sudo certbot certonly --webroot -w /var/www/vito-acme --force-renewal --noninteractive --agree-tos --deploy-hook 'systemctl reload apache2' --cert-name {!! escapeshellarg((string) $name) !!} -m {!! escapeshellarg((string) $email) !!}@foreach($domains as $domain) -d {!! escapeshellarg($domain) !!}@endforeach --verbose; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
