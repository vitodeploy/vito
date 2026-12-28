set -o pipefail 2>/dev/null || true
@if($isDebian)
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y --no-install-recommends cron
@endif
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y {{ $isDebian ? 'wget lsb-release rsyslog logrotate' : 'software-properties-common' }} curl zip unzip git gcc openssl ufw cron gnupg
git config --global user.email {!! escapeshellarg($email) !!}
git config --global user.name {!! escapeshellarg($name) !!}

@include('ssh.os.ensure-apt-source', $aptSource)
sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y mise
