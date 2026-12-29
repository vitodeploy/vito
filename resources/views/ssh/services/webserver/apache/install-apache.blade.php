export DEBIAN_FRONTEND=noninteractive

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install apache2 -y

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" install certbot python3-certbot-apache -y

sudo a2dismod mpm_prefork 2>/dev/null || true
sudo a2enmod mpm_event

sudo a2enmod proxy proxy_http proxy_fcgi proxy_wstunnel proxy_balancer lbmethod_byrequests lbmethod_bybusyness rewrite ssl headers setenvif

sudo a2dismod -f status autoindex > /dev/null
sudo sed -i 's|^\(\s*Alias /icons/\)|#\1|' /etc/apache2/mods-available/alias.conf

sudo sed -i "s/^export APACHE_RUN_USER=.*/export APACHE_RUN_USER={{ $user }}/" /etc/apache2/envvars
sudo sed -i "s/^export APACHE_RUN_GROUP=.*/export APACHE_RUN_GROUP={{ $user }}/" /etc/apache2/envvars
if [ -d /var/lock/apache2 ]; then
    sudo chown -R {!! escapeshellarg($user.':'.$user) !!} /var/lock/apache2
fi

echo "ServerName localhost" | sudo tee /etc/apache2/conf-available/vito.conf > /dev/null
sudo a2enconf vito

sudo mkdir -p /etc/systemd/system/apache2.service.d
sudo tee /etc/systemd/system/apache2.service.d/vito-override.conf > /dev/null <<'EOF'
[Service]
PrivateTmp=false
ProtectHome=false
EOF
sudo systemctl daemon-reload

sudo mkdir -p /var/www/vito-acme/.well-known/acme-challenge

sudo mkdir -p /etc/apache2/sites-available
sudo mkdir -p /etc/apache2/sites-enabled
