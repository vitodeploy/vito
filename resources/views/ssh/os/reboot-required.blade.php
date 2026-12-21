REBOOT_REQUIRED=0
if [ -f /var/run/reboot-required ]; then
  REBOOT_REQUIRED=1
@if ($isDebian)
else
  RUNNING_KERNEL=$(uname -r)
  KERNEL_FLAVOUR=$(printf '%s' "$RUNNING_KERNEL" | sed -E 's/^[0-9][^-]*-([0-9]+-)?//')
  NEWEST_KERNEL=$(ls -1 /boot 2>/dev/null | sed -n 's/^vmlinuz-//p' | awk -v flavour="$KERNEL_FLAVOUR" '{ f = $0; sub(/^[0-9][^-]*-([0-9]+-)?/, "", f); if (f == flavour) print }' | sort -V | tail -n 1 || true)
  RUNNING_BUILD=$(uname -v | grep -oE 'Debian [^ ]+' | cut -d' ' -f2 || true)
  INSTALLED_BUILD=$(dpkg-query -W -f='${Version}' "linux-image-$RUNNING_KERNEL" 2>/dev/null || true)
  if { [ -n "$NEWEST_KERNEL" ] && [ "$NEWEST_KERNEL" != "$RUNNING_KERNEL" ]; } || { [ -n "$RUNNING_BUILD" ] && [ -n "$INSTALLED_BUILD" ] && [ "$RUNNING_BUILD" != "$INSTALLED_BUILD" ]; }; then
    REBOOT_REQUIRED=1
  fi
@endif
fi
