@include('ssh.os.ensure-apt-source', $aptSource)

sudo apt-get install -y nodejs

node -v
npm -v
