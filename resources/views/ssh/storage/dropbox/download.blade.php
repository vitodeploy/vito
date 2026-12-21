curl -o {!! escapeshellarg($dest) !!} --location --request POST 'https://content.dropboxapi.com/2/files/download' \
--header 'Accept: application/json' \
--header {!! escapeshellarg('Dropbox-API-Arg: '.json_encode(['path' => $src])) !!} \
--header 'Authorization: Bearer {{ $token }}'
