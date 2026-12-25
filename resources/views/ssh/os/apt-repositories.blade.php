export LC_ALL=C
APT_UPDATE=$(sudo DEBIAN_FRONTEND=noninteractive apt-get update -o Acquire::AllowReleaseInfoChange::Label=true < /dev/null 2>&1) || true
@include('ssh.os.apt-sources')
@include('ssh.os.apt-update-output')
