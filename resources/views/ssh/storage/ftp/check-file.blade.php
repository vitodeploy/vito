ask() {
    curl {!! $flags !!}-sS --connect-timeout 30 --max-time 60 --ftp-method singlecwd -u {!! escapeshellarg($auth) !!} "$@"
}

look_for() {
    for list in 'NLST -a' 'NLST'; do
        code=0
        files=$(ask -l -X "$list" "$2") || code=$?
        case "$code" in
            0) break ;;
            9) return 0 ;;
            19 | 78) ;;
            *) exit 0 ;;
        esac
    done

    names=$(printf '%s\n' "$files" | tr -d '\r' | sed 's#/*$##; s#.*/##')

    if [ "$code" -ne 0 ] || printf '%s\n' "$names" | grep -qixF -- "$1"; then
        exit 0
    fi

    case "$1" in
        .*) files='' ;;
    esac

    if [ -n "$files" ] || printf '%s\n' "$names" | grep -qxF .; then
        echo 'vito-storage-file-not-found'
    fi

    exit 0
}

code=0
ask -I -o /dev/null {!! escapeshellarg($url) !!} || code=$?

case "$code" in
    9 | 19 | 78) ;;
    *) exit 0 ;;
esac

@foreach ($folders as [$name, $folder])
look_for {!! escapeshellarg($name) !!} {!! escapeshellarg($folder) !!}
@endforeach
