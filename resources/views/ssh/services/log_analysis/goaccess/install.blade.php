@include('ssh.os.ensure-apt-source', $aptSource)

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install goaccess jq -y

sudo mkdir -p /var/lib/goaccess

sudo chown {{ $user }}:{{ $user }} /var/lib/goaccess
