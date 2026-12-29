command -v add-apt-repository > /dev/null || sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install -y software-properties-common < /dev/null || { echo 'VITO_APT_MSG|Vito could not install software-properties-common, which is needed to add a PPA.'; echo VITO_SSH_ERROR; exit 1; }
sudo add-apt-repository -y -n {!! $ppa !!} < /dev/null || { echo 'VITO_APT_MSG|add-apt-repository could not add the PPA. Check the name and that Launchpad is reachable.'; echo VITO_SSH_ERROR; exit 1; }
@include('ssh.os.apt-repositories')
