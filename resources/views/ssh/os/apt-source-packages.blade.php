PKG_FAIL=""
PKG_NOLIST=""
: > "$PKG_LIST"
INDEXES=$(apt-get indextargets --format '$(FILENAME)' {!! $repoFilter !!} 'Created-By: Packages' 2>/dev/null || true)
if [ -z "$INDEXES" ]; then
  PKG_NOLIST=1
else
  ARCHS="$(dpkg --print-architecture) $(dpkg --print-foreign-architectures | tr '\n' ' ') all"
  : > "$T/index"
  for f in $INDEXES; do
    /usr/lib/apt/apt-helper cat-file "$f" >> "$T/index" 2>/dev/null || PKG_FAIL="Vito could not read the package list $f."
    echo >> "$T/index"
  done
  awk -v archs="$ARCHS" 'BEGIN { n = split(archs, list, " "); for (i = 1; i <= n; i++) ok[list[i]] = 1 } /^Package: / { p = $2 } /^Architecture: / { a = $2 } /^$/ { if (p != "" && (a in ok)) print p; p = ""; a = "" }' "$T/index" | sort -u > "$T/names" || PKG_FAIL="Vito could not read the package lists."
  dpkg-query -W -f='${db:Status-Abbrev} ${Package} ${Version}\n' > "$T/installed" 2>/dev/null || PKG_FAIL="Vito could not list the installed packages (dpkg-query failed)."
  awk 'NR == FNR {names[$1] = 1; next} substr($1, 2, 1) == "i" && ($2 in names) {print $2 " " $3}' "$T/names" "$T/installed" > "$T/candidates" || PKG_FAIL="Vito could not list the installed packages."
  while [ -z "$PKG_FAIL" ] && read -r name installed; do
    if ! MADISON=$(apt-cache madison "$name" < /dev/null 2>/dev/null); then
      PKG_FAIL="Vito could not read package versions from apt (apt-cache madison failed)."
      break
    fi
    [ -n "$MADISON" ] || continue
    OFFERS=$(printf '%s\n' "$MADISON" | awk -F'|' -v v="$installed" -v m={!! $oldMatch !!} '{ gsub(/[[:space:]]/, "", $2) } index($3, m) { if ($2 == v) old = 1; next } $2 == v { other = 1; next } { versions = versions " " $2 } END { print NR == 0 ? "none" : (old ? "old" : (other ? "other" : ("versions" versions))) }' || true)
    case "$OFFERS" in
      old) echo "$name $installed" >> "$PKG_LIST" ;;
      versions*)
        NEWEST=1
        for candidate in ${OFFERS#versions}; do
          dpkg --compare-versions "$installed" gt "$candidate" || { NEWEST=0; break; }
        done
        [ "$NEWEST" = 0 ] || echo "$name $installed" >> "$PKG_LIST"
        ;;
      *) ;;
    esac
  done < "$T/candidates"
fi
