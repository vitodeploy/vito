code=0
curl -k -sS --connect-timeout 30 -r 0-0 -o /dev/null -u {!! escapeshellarg($auth) !!} {!! escapeshellarg($url) !!} || code=$?
if [ "$code" -eq 78 ]; then echo 'vito-storage-file-not-found'; fi
