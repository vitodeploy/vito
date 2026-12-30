@include('ssh.os.ensure-apt-source', $aptSource)

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y nodejs

node -v
npm -v
