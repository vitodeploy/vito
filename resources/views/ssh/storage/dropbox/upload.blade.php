echo 'dropbox-reply:'
curl -sb --location --request POST 'https://content.dropboxapi.com/2/files/upload' \
--header 'Accept: application/json' \
--header {!! escapeshellarg('Dropbox-API-Arg: '.json_encode(['path' => $dest])) !!} \
--header 'Content-Type: text/plain; charset=dropbox-cors-hack' \
--header 'Authorization: Bearer {{ $token }}' \
--data-binary {!! escapeshellarg('@'.$src) !!}
echo 'dropbox-reply-end'
