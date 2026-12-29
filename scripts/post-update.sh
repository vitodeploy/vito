echo "Running post-update script..."

echo "Removing legacy plugins..."
rm -rf storage/plugins/*/

echo "Updating the SSH key of the instance..."
php artisan ssh-key:generate --upgrade

V_VHOST=/etc/nginx/sites-available/vito

if dpkg -s php8.4-fpm > /dev/null 2>&1 && grep -q "php8\.4-fpm\.sock" "$V_VHOST" 2>/dev/null; then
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
  sudo update-alternatives --set php /usr/bin/php8.4
  sudo systemctl start cron

  if [[ -f /etc/php/8.5/fpm/pool.d/www.conf ]]; then
    sudo sed -i "s/www-data/vito/g" /etc/php/8.5/fpm/pool.d/www.conf
    sudo sed -i "s/memory_limit = .*/memory_limit = 1G/" /etc/php/8.5/fpm/php.ini
    sudo sed -i "s/upload_max_filesize = .*/upload_max_filesize = 1G/" /etc/php/8.5/fpm/php.ini
    sudo sed -i "s/post_max_size = .*/post_max_size = 1G/" /etc/php/8.5/fpm/php.ini
    sudo systemctl enable php8.5-fpm
  fi

  if sudo systemctl restart php8.5-fpm && [[ -S /run/php/php8.5-fpm.sock ]]; then
    sudo cp "$V_VHOST" "$V_VHOST.php84.bak"
    sudo sed -i "s/php8\.4-fpm\.sock/php8.5-fpm.sock/" "$V_VHOST"
    if sudo nginx -t && sudo systemctl reload nginx; then
      sudo rm -f "$V_VHOST.php84.bak"
      sudo update-alternatives --set php /usr/bin/php8.5
      sudo systemctl disable --now php8.4-fpm
      sudo supervisorctl restart worker:*
      sudo supervisorctl restart websocket 2>/dev/null || true
      echo "✅ PHP upgraded to 8.5"
    else
      sudo mv "$V_VHOST.php84.bak" "$V_VHOST"
      sudo systemctl reload nginx
      echo "❌ Nginx could not switch to PHP 8.5; Vito keeps running on PHP 8.4. The next update retries."
    fi
  else
    echo "❌ PHP 8.5 could not be installed or started; Vito keeps running on PHP 8.4. The next update retries."
  fi
fi
