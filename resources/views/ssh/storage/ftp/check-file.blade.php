code=0
curl {!! $flags !!}-sS --connect-timeout 30 --ftp-method nocwd -I -o /dev/null -u {!! escapeshellarg($auth) !!} {!! escapeshellarg($url) !!} || code=$?
if [ "$code" -eq 78 ]; then echo 'file-not-found'; fi
