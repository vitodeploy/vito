  REKEYED=$(sudo awk -v ranges={!! $lines !!} -v key={!! $keyring !!} -v deb822={{ $deb822 }} '
    BEGIN { n = split(ranges, r, " "); for (i = 1; i <= n; i++) { split(r[i], p, ":"); first[p[1]] = 1; last[p[2]] = 1 } }
    deb822 == 0 && (NR in first) && match($0, /^[ \t]*(#[ \t]*)?deb(-src)?[ \t]+/) {
      head = substr($0, 1, RLENGTH); rest = substr($0, RLENGTH + 1); opts = "signed-by=" key
      if (match(rest, /^\[[^]]*\][ \t]+/)) {
        n = split(substr(rest, 2, RLENGTH - 1), o, /[] \t]+/); rest = substr(rest, RLENGTH + 1)
        for (i = 1; i <= n; i++) if (o[i] != "" && tolower(o[i]) !~ /^signed-by=/) opts = opts " " o[i]
      }
      print head "[" opts "] " rest
      next
    }
    deb822 == 1 && (NR in first) { inside = 1; done = 0; skip = 0 }
    inside {
      if (tolower($0) ~ /^signed-by:/) { if (!done) print "Signed-By: " key; done = 1; skip = 1 }
      else if (/^[ \t]*#/) print
      else if (!(skip && /^[ \t]/)) { skip = 0; print }
      if (NR in last) { if (!done) print "Signed-By: " key; inside = 0 }
      next
    }
    { print }
  ' {!! $path !!}) && [ -n "$REKEYED" ] || { echo 'VITO_APT_MSG|Vito could not rewrite the repository file.'; echo VITO_SSH_ERROR; exit 1; }
  printf '%s\n' "$REKEYED" | sudo tee {!! $path !!} > /dev/null
