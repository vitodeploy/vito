code=0
curl {!! $flags !!}-sS --connect-timeout 30 --ftp-method singlecwd -I -o /dev/null -u {!! escapeshellarg($auth) !!} {!! escapeshellarg($url) !!} || code=$?
if [ "$code" -eq 78 ]; then echo 'vito-storage-file-not-found'; fi
