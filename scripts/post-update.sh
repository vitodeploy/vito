echo "Running post-update script..."

echo "Removing legacy plugins..."
rm -rf storage/plugins/*/

echo "Updating the SSH key of the instance..."
php artisan ssh-key:generate --upgrade

if dpkg -s php8.4-fpm > /dev/null 2>&1 && ! dpkg -s php8.5-fpm > /dev/null 2>&1; then
  echo "Upgrading PHP 8.4 to 8.5..."
  . /etc/os-release
  V_DISTRO_CODENAME="${UBUNTU_CODENAME:-${VERSION_CODENAME}}"
  command -v gpg > /dev/null || sudo env DEBIAN_FRONTEND=noninteractive apt-get install -y gnupg
  V_KEY_HOME=$(mktemp -d)
  chmod 700 "$V_KEY_HOME"
  curl -fsSL --proto '=https' --max-time 30 https://packages.sury.org/php/apt.gpg -o "$V_KEY_HOME/k"
  gpg --homedir "$V_KEY_HOME" --batch --quiet --import "$V_KEY_HOME/k"
  gpg --homedir "$V_KEY_HOME" --batch --export 15058500A0235D97F5D10063B188E2B695BD4743 > "$V_KEY_HOME/keyring.gpg"
  sudo install -D -m 644 "$V_KEY_HOME/keyring.gpg" /usr/share/keyrings/sury-php-archive-keyring.gpg
  rm -rf "$V_KEY_HOME"
  sudo rm -f /etc/apt/sources.list.d/*ondrej*php*
  echo "deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ ${V_DISTRO_CODENAME} main" | sudo tee /etc/apt/sources.list.d/php.list > /dev/null
  sudo apt-get update
  sudo systemctl stop cron
  sudo env DEBIAN_FRONTEND=noninteractive apt-get install -y php8.5 php8.5-fpm php8.5-mbstring php8.5-gd php8.5-xml php8.5-curl php8.5-zip php8.5-bcmath php8.5-soap php8.5-redis php8.5-sqlite3 php8.5-intl
  sudo systemctl start cron

  if [[ -f /etc/php/8.5/fpm/pool.d/www.conf ]]; then
    sudo sed -i "s/www-data/vito/g" /etc/php/8.5/fpm/pool.d/www.conf
    sudo sed -i "s/memory_limit = .*/memory_limit = 1G/" /etc/php/8.5/fpm/php.ini
    sudo sed -i "s/upload_max_filesize = .*/upload_max_filesize = 1G/" /etc/php/8.5/fpm/php.ini
    sudo sed -i "s/post_max_size = .*/post_max_size = 1G/" /etc/php/8.5/fpm/php.ini
    sudo systemctl enable php8.5-fpm
    sudo systemctl restart php8.5-fpm
    sudo update-alternatives --set php /usr/bin/php8.5
    sudo sed -i "s/php8\.4-fpm\.sock/php8.5-fpm.sock/" /etc/nginx/sites-available/vito
    if sudo nginx -t; then
      sudo systemctl reload nginx
      sudo systemctl disable --now php8.4-fpm
    fi
    sudo supervisorctl restart worker:*
    sudo supervisorctl restart websocket 2>/dev/null || true
    echo "✅ PHP upgraded to 8.5"
  else
    echo "❌ PHP 8.5 could not be installed; Vito keeps running on PHP 8.4."
  fi
fi
