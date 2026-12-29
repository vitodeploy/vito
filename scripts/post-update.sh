echo "Running post-update script..."

echo "Removing legacy plugins..."
rm -rf storage/plugins/*/

echo "Updating the SSH key of the instance..."
php artisan ssh-key:generate --upgrade

V_VHOST=/etc/nginx/sites-available/vito
V_VHOST_BACKUP="$V_VHOST.php84.bak"

if dpkg -s php8.4-fpm > /dev/null 2>&1 && { grep -q "php8\.4-fpm\.sock" "$V_VHOST" 2>/dev/null || [[ -f "$V_VHOST_BACKUP" ]]; }; then
  echo "Upgrading PHP 8.4 to 8.5..."
  . /etc/os-release
  V_DISTRO_CODENAME="${UBUNTU_CODENAME:-${VERSION_CODENAME}}"
  V_PHP_LIST=/etc/apt/sources.list.d/php.list
  V_PHP_LIST_EXISTED=""
  V_PHP_LIST_OLD=""
  V_PHP_LIST_READ=1
  if [[ -f "$V_PHP_LIST" ]]; then
    V_PHP_LIST_EXISTED=1
    V_PHP_LIST_OLD=$(sudo cat "$V_PHP_LIST") || V_PHP_LIST_READ=""
  fi
  V_SURY_READY=""
  V_PHP85_INSTALLED=""
  V_MODULE_ERROR=""
  V_SWITCHED=""
  V_NGINX_84=""
  V_NGINX_84_FILES=""
  command -v gpg > /dev/null || sudo env DEBIAN_FRONTEND=noninteractive apt-get install -y gnupg
  V_KEY_HOME=$(mktemp -d)
  chmod 700 "$V_KEY_HOME"
  if [[ -n "$V_PHP_LIST_READ" ]] \
    && curl -fsSL --proto '=https' --max-time 30 https://packages.sury.org/php/apt.gpg -o "$V_KEY_HOME/k" \
    && gpg --homedir "$V_KEY_HOME" --batch --quiet --import "$V_KEY_HOME/k" \
    && gpg --homedir "$V_KEY_HOME" --batch --export 15058500A0235D97F5D10063B188E2B695BD4743 > "$V_KEY_HOME/keyring.gpg" \
    && [[ -s "$V_KEY_HOME/keyring.gpg" ]] \
    && sudo install -D -m 644 "$V_KEY_HOME/keyring.gpg" /usr/share/keyrings/sury-php-archive-keyring.gpg \
    && echo "deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ ${V_DISTRO_CODENAME} main" | sudo tee "$V_PHP_LIST" > /dev/null \
    && { sudo apt-get update || true; } \
    && apt-cache policy php8.5-fpm | grep -q "packages.sury.org"; then
    V_SURY_READY=1
    sudo rm -f /etc/apt/sources.list.d/*ondrej*php*
    sudo apt-get update
  else
    if [[ -z "$V_PHP_LIST_READ" ]]; then
      echo "❌ $V_PHP_LIST could not be read; the PHP sources are left as they were."
    else
      echo "❌ packages.sury.org has no PHP 8.5 for '${V_DISTRO_CODENAME}' or could not be reached; the PHP sources are left as they were."
      if [[ -n "$V_PHP_LIST_EXISTED" ]]; then
        printf '%s\n' "$V_PHP_LIST_OLD" | sudo tee "$V_PHP_LIST" > /dev/null
      else
        sudo rm -f "$V_PHP_LIST"
      fi
    fi
    sudo apt-get update
  fi
  rm -rf "$V_KEY_HOME"

  if [[ -n "$V_SURY_READY" ]]; then
    V_PHP85_EXTRA=$(dpkg-query -W -f '${db:Status-Abbrev} ${Package}\n' 'php8.4-*' 2>/dev/null | awk '$1 == "ii" {print $2}' | sed 's/^php8\.4-/php8.5-/' | while read -r V_PACKAGE; do apt-cache show "$V_PACKAGE" > /dev/null 2>&1 && echo "$V_PACKAGE"; done)
    trap 'sudo update-alternatives --set php /usr/bin/php8.4; sudo systemctl start cron' EXIT
    trap 'exit 1' INT TERM HUP
    sudo systemctl stop cron
    sudo env DEBIAN_FRONTEND=noninteractive apt-get install -y php8.5 php8.5-fpm php8.5-mbstring php8.5-gd php8.5-xml php8.5-curl php8.5-zip php8.5-bcmath php8.5-soap php8.5-redis php8.5-sqlite3 php8.5-intl $V_PHP85_EXTRA && V_PHP85_INSTALLED=1
    sudo update-alternatives --set php /usr/bin/php8.4
    sudo systemctl start cron || echo "⚠️ Cron did not start again. Start it with 'sudo systemctl start cron'."
    trap - EXIT INT TERM HUP
    if V_MODULES_84=$(php8.4 -m 2> /dev/null) && V_MODULES_85=$(php8.5 -m 2> /dev/null) && [[ -n "$V_MODULES_84" && -n "$V_MODULES_85" ]]; then
      V_MISSING_MODULES=$(LC_ALL=C comm -23 <(LC_ALL=C sort -u <<< "$V_MODULES_84") <(LC_ALL=C sort -u <<< "$V_MODULES_85") | tr '\n' ' ')
      [[ -n "${V_MISSING_MODULES// /}" ]] && V_MODULE_ERROR="PHP 8.5 is missing these PHP 8.4 modules: ${V_MISSING_MODULES}"
    else
      V_MODULE_ERROR="the PHP 8.4 and 8.5 module lists could not be read"
    fi
  fi

  if [[ -n "$V_PHP85_INSTALLED" ]] \
    && [[ -z "$V_MODULE_ERROR" ]] \
    && sudo sed -i "s/www-data/vito/g" /etc/php/8.5/fpm/pool.d/www.conf \
    && sudo sed -i "s/memory_limit = .*/memory_limit = 1G/" /etc/php/8.5/fpm/php.ini \
    && sudo sed -i "s/upload_max_filesize = .*/upload_max_filesize = 1G/" /etc/php/8.5/fpm/php.ini \
    && sudo sed -i "s/post_max_size = .*/post_max_size = 1G/" /etc/php/8.5/fpm/php.ini \
    && sudo systemctl enable php8.5-fpm \
    && sudo systemctl restart php8.5-fpm \
    && [[ -S /run/php/php8.5-fpm.sock ]]; then
    if { [[ -f "$V_VHOST_BACKUP" ]] || { sudo cp "$V_VHOST" "$V_VHOST_BACKUP.tmp" && sudo mv "$V_VHOST_BACKUP.tmp" "$V_VHOST_BACKUP"; }; } \
      && sudo sed -i "s/php8\.4-fpm\.sock/php8.5-fpm.sock/" "$V_VHOST" \
      && sudo nginx -t \
      && V_NGINX_DUMP=$(sudo nginx -T 2> /dev/null) \
      && { ! grep -q "php8\.4-fpm\.sock" <<< "$V_NGINX_DUMP" || { V_NGINX_84=1; V_NGINX_84_FILES=$(awk '/^# configuration file /{f=substr($4, 1, length($4) - 1)} /php8\.4-fpm\.sock/ && f{print f}' <<< "$V_NGINX_DUMP" | sort -u | paste -sd ' ' -); false; }; } \
      && sudo systemctl reload nginx \
      && sudo update-alternatives --set php /usr/bin/php8.5; then
      sudo rm -f "$V_VHOST_BACKUP"
      sudo systemctl disable --now php8.4-fpm
      sudo supervisorctl restart worker:* || echo "⚠️ The workers did not restart. Run 'sudo supervisorctl status' and restart them with 'sudo supervisorctl restart worker:*'."
      sudo supervisorctl restart websocket 2>/dev/null || true
      V_SWITCHED=1
      echo "✅ PHP upgraded to 8.5"
    fi
  fi

  if [[ -z "$V_SWITCHED" ]]; then
    [[ -n "$V_MODULE_ERROR" ]] && echo "❌ ${V_MODULE_ERROR}"
    [[ -n "$V_NGINX_84" ]] && echo "❌ Another Nginx config still uses the PHP 8.4 socket (php8.4-fpm.sock)${V_NGINX_84_FILES:+: ${V_NGINX_84_FILES}}. Change it to php8.5-fpm.sock, then run the update again."
    sudo rm -f "$V_VHOST_BACKUP.tmp"
    V_CLI_RESTORED=""
    sudo update-alternatives --set php /usr/bin/php8.4 && V_CLI_RESTORED=1
    if sudo systemctl enable --now php8.4-fpm \
      && { [[ ! -f "$V_VHOST_BACKUP" ]] || sudo mv "$V_VHOST_BACKUP" "$V_VHOST"; } \
      && ! grep -q "php8\.5-fpm\.sock" "$V_VHOST" \
      && sudo nginx -t \
      && sudo systemctl reload nginx; then
      dpkg -s php8.5-fpm > /dev/null 2>&1 && sudo systemctl disable --now php8.5-fpm
      if [[ -n "$V_CLI_RESTORED" ]]; then
        echo "❌ Vito could not move to PHP 8.5 and keeps running on PHP 8.4. The next update retries."
      else
        echo "❌ Vito could not move to PHP 8.5. Nginx is back on PHP 8.4, but the php command still points at PHP 8.5; run 'sudo update-alternatives --install /usr/bin/php php /usr/bin/php8.4 84 && sudo update-alternatives --set php /usr/bin/php8.4'. The next update retries."
      fi
    else
      echo "❌ Vito could not move to PHP 8.5, and Nginx could not be switched back to PHP 8.4, so PHP 8.5 FPM is left running. Fix the Nginx configuration ('sudo nginx -t') and run the update again."
    fi
  fi
fi
