for f in /etc/apt/sources.list /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources; do
  [ -f "$f" ] || continue
  echo "VITO_APT_FILE|$f|$(sudo sha256sum "$f" | cut -d' ' -f1)"
  case "$f" in *.sources) DEB822=1 ;; *) DEB822=0 ;; esac
  sudo head -c 65536 "$f" | awk -v deb822="$DEB822" '
    /^[ \t\r]*$/ { print ""; keep = 0; next }
    deb822 == 0 {
      if (!match($0, /^[ \t]*(#[ \t]*)?deb(-src)?[ \t]+/)) { print "#"; next }
      head = substr($0, 1, RLENGTH); rest = substr($0, RLENGTH + 1)
      if (match(rest, /^\[[^]]*\][ \t]+/)) { head = head substr(rest, 1, RLENGTH); rest = substr(rest, RLENGTH + 1) }
      if (rest !~ /^[A-Za-z][A-Za-z0-9+.-]*:[^ \t]/) { print "#"; next }
      sub(/#.*/, "", rest)
      print head rest
      next
    }
    /^[ \t]*#/ { print "#"; next }
    !/^[ \t]/ { keep = (tolower($0) ~ /^(types|uris|suites|components|architectures|signed-by|enabled):/) }
    { print (keep ? $0 : "#") }
  ' | sed -E '{!! \App\SSH\OS\AptRepositories::REDACT !!}; s/^/|/'
  echo
  [ "$(sudo stat -L -c %s "$f")" -le 65536 ] || echo "VITO_APT_TRUNCATED|$f"
done
echo "VITO_OS_CODENAME|$( { . /etc/os-release && printf '%s' "${VERSION_CODENAME:-}"; } 2>/dev/null || true)"
KEY_HOME=$(mktemp -d)
KEYRINGS=$( { sudo grep -hoE 'signed-by=[^] ,]+' /etc/apt/sources.list /etc/apt/sources.list.d/*.list 2>/dev/null | cut -d= -f2-; sudo grep -hiE '^[[:space:]]*signed-by:[[:space:]]*/' /etc/apt/sources.list.d/*.sources 2>/dev/null | sed -E 's/^[^:]*:[[:space:]]*//; s/[[:space:]]+$//'; } | grep -E '^/[A-Za-z0-9._/+-]+$' | sort -u | head -n 50 || true)
for k in $KEYRINGS; do
  if ! sudo test -f "$k"; then echo "VITO_APT_KEY|$k|missing"; continue; fi
  if ! command -v gpg > /dev/null; then echo "VITO_APT_KEY|$k|unreadable"; continue; fi
  if ! KEY_OUT=$(sudo head -c 1048576 "$k" | gpg --homedir "$KEY_HOME" --batch --with-colons --import-options show-only --import 2>/dev/null); then echo "VITO_APT_KEY|$k|unreadable"; continue; fi
  echo "VITO_APT_KEY|$k|ok"
  printf '%s\n' "$KEY_OUT" | grep -E '^(pub|sub|fpr):' | sed 's/^/|/' || true
done
rm -rf "$KEY_HOME"
