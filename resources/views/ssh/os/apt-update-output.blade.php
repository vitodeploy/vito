echo VITO_APT_UPDATE
printf '%s\n' "$APT_UPDATE" | sed -E '{!! \App\SSH\OS\AptRepositories::REDACT !!}; s/^/|/'
echo
