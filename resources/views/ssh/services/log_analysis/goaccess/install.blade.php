@include('ssh.os.ensure-apt-source', $aptSource)

sudo DEBIAN_FRONTEND=noninteractive apt-get install goaccess jq -y

sudo mkdir -p /var/lib/goaccess

sudo chown {{ $user }}:{{ $user }} /var/lib/goaccess
