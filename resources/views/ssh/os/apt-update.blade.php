APT_UPDATE_DEADLINE=$(( $(date +%s) + {{ (int) ($lockWait ?? 120) }} ))
while :; do
  APT_UPDATE_STATUS=0
  APT_UPDATE=$(sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get update -o Acquire::AllowReleaseInfoChange::Label=true < /dev/null 2>&1) || APT_UPDATE_STATUS=$?
  if [ "$APT_UPDATE_STATUS" -eq 0 ] || ! grep -qE 'Could not get lock|Unable to lock directory' <<< "$APT_UPDATE"; then
    break
  fi
  if [ "$(date +%s)" -ge "$APT_UPDATE_DEADLINE" ]; then
    printf '%s\n' "$APT_UPDATE" | sed -E '{!! \App\SSH\OS\AptRepositories::REDACT !!}'
    echo "VITO_SSH_ERROR: apt is busy (lists lock held by another process)"
    exit 1
  fi
  sleep 5
done
