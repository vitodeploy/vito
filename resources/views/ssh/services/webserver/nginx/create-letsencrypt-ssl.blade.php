if ! sudo certbot certonly --force-renewal --nginx --noninteractive --agree-tos --cert-name {!! escapeshellarg((string) $name) !!} -m {!! escapeshellarg((string) $email) !!}@foreach($domains as $domain) -d {!! escapeshellarg($domain) !!}@endforeach --verbose; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
