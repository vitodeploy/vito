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
for f in /etc/apt/sources.list /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources; do
  { [ -f "$f" ] && [ "$f" != {!! $file !!} ]; } || continue
  case "$f" in *.sources) DEB822=1 ;; *) DEB822=0 ;; esac
  if sudo awk -v m={!! $serviceMatch !!} -v req={!! $versionMatch !!} -v deb822="$DEB822" '
    BEGIN { n = split(m, ms, " ") }
    function hit(s,   i) { if (req != "" && !index(s, req)) return 0; for (i = 1; i <= n; i++) if (index(s, ms[i])) return 1; return 0 }
    function stanza() { if (types ~ /(^|[ \t])deb([ \t]|$)/ && tolower(enabled) != "no" && hit(uris " " comps)) found = 1; types = ""; enabled = ""; uris = ""; comps = "" }
    deb822 == 0 { if ($0 ~ /^[ \t]*deb[ \t]/ && hit($0)) found = 1; next }
    /^[ \t]*#/ { next }
    /^[ \t]*$/ { stanza(); next }
    tolower($1) == "types:" { types = $0; sub(/^[^:]*:/, "", types) }
    tolower($1) == "enabled:" { enabled = $2 }
    tolower($1) == "uris:" { uris = $0 }
    tolower($1) == "components:" { comps = $0 }
    END { stanza(); exit !found }
  ' "$f"; then PRESENT="$f"; break; fi
done
if [ -n "$PRESENT" ]; then
  echo "VITO_APT_SOURCE_PRESENT|$PRESENT"
else
@include('ssh.os.apt-key-install')
  printf 'deb [signed-by=%s%s] %s %s %s\n' {!! $keyring !!} "$ARCH_OPT" {!! $uri !!} {!! $suite !!} {!! $components !!} | sudo tee {!! $file !!} > /dev/null
  sudo chmod 644 {!! $file !!}
fi
sudo DEBIAN_FRONTEND=noninteractive apt-get update -o Acquire::AllowReleaseInfoChange::Label=true < /dev/null
