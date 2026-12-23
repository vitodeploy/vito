VITO_CODENAME=$( { . /etc/os-release && printf '%s' "${VERSION_CODENAME:-}"; } 2>/dev/null || true)
[ -n "$VITO_CODENAME" ] || VITO_CODENAME=$(lsb_release -sc 2>/dev/null || true)
case "$VITO_CODENAME" in
  ''|*[!a-z]*) echo 'VITO_APT_MSG|Vito could not detect the OS codename of this server.'; echo VITO_SSH_ERROR; exit 1 ;;
esac
@if ($arch)
ARCH_OPT=" arch=$(dpkg --print-architecture)"
@else
ARCH_OPT=""
@endif
PRESENT=""
KEY_CONFLICT=""
NATIVE_ARCH=$(dpkg --print-architecture)
for f in /etc/apt/sources.list /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources; do
  { [ -f "$f" ] && [ "$f" != {!! $file !!} ]; } || continue
  case "$f" in *.sources) DEB822=1 ;; *) DEB822=0 ;; esac
  if FOUND_KEY=$(sudo awk -v m={!! $serviceMatch !!} -v req={!! $versionMatch !!} -v native="$NATIVE_ARCH" -v u={!! $uri !!} -v su={!! $suite !!} -v deb822="$DEB822" '
    BEGIN { n = split(m, ms, " "); u = norm(u) }
    function norm(s) { sub(/^[A-Za-z0-9+.-]+:\/\//, "", s); sub(/\/+$/, "", s); return tolower(s) }
    function svc(s,   i, j, k, w, x) { k = split(s, w, /[ \t]+/); for (j = 1; j <= k; j++) { if (w[j] == "") continue; x = norm(w[j]); for (i = 1; i <= n; i++) if (x == ms[i] || index(x, ms[i] "/") == 1) return 1 } return 0 }
    function has(list, value,   i, k, w) { k = split(list, w, /[ \t,]+/); for (i = 1; i <= k; i++) if (w[i] == value) return 1; return 0 }
    function archok(s) { return s == "" || has(s, native) || has(s, "all") }
    function off(v) { v = tolower(v); return v == "no" || v == "false" || v == "0" || v == "off" || v == "disable" || v == "without" }
    function consider(uris, suites, text, archs, key, trusted,   i, k, w) {
      if (!svc(uris)) return
      if ((req == "" || index(text, req)) && archok(archs)) { found = 1; return }
      if (has(suites, su)) { k = split(uris, w, /[ \t]+/); for (i = 1; i <= k; i++) if (w[i] != "" && norm(w[i]) == u) conflict = (trusted != "" ? "UNSUPPORTED" : (key == "" ? "NOKEY" : (key ~ /^\/[^ \t,]+$/ ? "KEY " key : "UNSUPPORTED"))) }
    }
    function stanza() { if (types ~ /(^|[ \t])deb([ \t]|$)/ && !off(enabled)) consider(uris, suites, uris " " comps, archs, key, trusted); types = ""; enabled = ""; uris = ""; suites = ""; comps = ""; archs = ""; key = ""; trusted = ""; inkey = 0; field = "" }
    deb822 == 0 {
      if ($0 !~ /^[ \t]*deb[ \t]/) next
      line = $0; opts = ""; a = ""; k = ""; t = ""
      if (match(line, /\[[^]]*\]/)) { opts = substr(line, RSTART + 1, RLENGTH - 2); line = substr(line, 1, RSTART - 1) " " substr(line, RSTART + RLENGTH) }
      c = split(opts, o, /[ \t]+/); for (i = 1; i <= c; i++) { if (o[i] ~ /^arch=/) a = substr(o[i], 6); if (o[i] ~ /^signed-by=/) k = substr(o[i], 11); if (o[i] ~ /^trusted=/) t = substr(o[i], 9) }
      c = split(line, w, /[ \t]+/); x = 0; for (i = 1; i <= c; i++) if (w[i] != "") f[++x] = w[i]
      consider(f[2], f[3], line, a, k, t)
      next
    }
    /^[ \t]*#/ { next }
    /^[ \t]*$/ { stanza(); next }
    /^[ \t]/ {
      if (inkey) key = "inline"
      else if (field == "types:") types = types " " $0
      else if (field == "uris:") uris = uris " " $0
      else if (field == "suites:") suites = suites " " $0
      else if (field == "components:") comps = comps " " $0
      else if (field == "architectures:") archs = archs " " $0
      else if (field == "enabled:") enabled = enabled $1
      else if (field == "trusted:") trusted = trusted $1
      next
    }
    { inkey = 0; field = tolower($1) }
    tolower($1) == "types:" { types = $0; sub(/^[^:]*:/, "", types) }
    tolower($1) == "enabled:" { enabled = $2 }
    tolower($1) == "uris:" { uris = $0; sub(/^[^:]*:/, "", uris) }
    tolower($1) == "suites:" { suites = $0; sub(/^[^:]*:/, "", suites) }
    tolower($1) == "components:" { comps = $0 }
    tolower($1) == "architectures:" { archs = $0; sub(/^[^:]*:/, "", archs) }
    tolower($1) == "trusted:" { trusted = $2 }
    tolower($1) == "signed-by:" { key = $0; sub(/^[^:]*:[ \t]*/, "", key); sub(/[ \t]+$/, "", key); if (key == "") key = "inline"; inkey = 1 }
    END { stanza(); if (!found && conflict != "") print conflict; exit !found }
  ' "$f"); then PRESENT="$f"; break; fi
  [ -z "$FOUND_KEY" ] || [ "$FOUND_KEY" = "KEY "{!! $keyring !!} ] || KEY_CONFLICT=1
done
if [ -n "$PRESENT" ]; then
  echo "VITO_APT_SOURCE_PRESENT|$PRESENT"
@foreach ($unsupportedCodenames as $codename)
elif [ "$VITO_CODENAME" = {!! $codename !!} ]; then
  echo "VITO_APT_MSG|Vito installs {!! $label !!} from a source that has no packages for $VITO_CODENAME. Upgrade the server to a newer release."
  echo VITO_SSH_ERROR
  exit 1
@endforeach
elif [ -n "$KEY_CONFLICT" ]; then
  echo "VITO_APT_MSG|Another apt source for {!! $label !!} uses the same address with a different signing key. Remove or fix it under Security > Repositories, then try again."
  echo VITO_SSH_ERROR
  exit 1
else
@include('ssh.os.apt-key-install')
  printf 'deb [signed-by=%s%s] %s %s %s\n' {!! $keyring !!} "$ARCH_OPT" {!! $uri !!} {!! $suite !!} {!! $components !!} | sudo tee {!! $file !!} > /dev/null
  sudo chmod 644 {!! $file !!}
fi
sudo DEBIAN_FRONTEND=noninteractive apt-get update -o Acquire::AllowReleaseInfoChange::Label=true < /dev/null
