echo VITO_APT_UPDATE
printf '%s\n' "$APT_UPDATE" | sed -E 's#://[^/[:space:]]*@#://#g; s/^/|/'
echo
