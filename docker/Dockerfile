FROM ubuntu:24.04

WORKDIR /var/www/html

ENV DEBIAN_FRONTEND=noninteractive

RUN apt-get update && apt-get upgrade -y && apt-get autoremove -y

RUN apt-get install -y software-properties-common curl zip unzip gcc nginx redis-server git \
  cron gnupg gosu curl ca-certificates zip unzip supervisor libcap2-bin libpng-dev \
  dnsutils librsvg2-bin fswatch wget openssh-client \
  && KEY_HOME=$(mktemp -d) \
  && curl -fsSL --proto '=https' --max-time 30 https://packages.sury.org/php/apt.gpg -o "$KEY_HOME/k" \
  && gpg --homedir "$KEY_HOME" --batch --quiet --import "$KEY_HOME/k" \
  && gpg --homedir "$KEY_HOME" --batch --export 15058500A0235D97F5D10063B188E2B695BD4743 > /usr/share/keyrings/sury-php-archive-keyring.gpg \
  && rm -rf "$KEY_HOME" \
  && echo "deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ noble main" > /etc/apt/sources.list.d/php.list \
  && apt-get update \
  && apt-get install -y php8.5 php8.5-fpm php8.5-mbstring php8.5-mcrypt php8.5-gd php8.5-xml \
  php8.5-curl php8.5-gettext php8.5-zip php8.5-bcmath php8.5-soap php8.5-redis php8.5-sqlite3 php8.5-intl

COPY docker/php.ini /etc/php/8.5/cli/conf.d/99-vito.ini
COPY docker/php.ini /etc/php/8.5/fpm/conf.d/99-vito.ini

RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

RUN rm -rf /var/www/html
COPY . /var/www/html
RUN composer install --no-dev
RUN chown www-data:www-data /var/www \
  && chown -R www-data:www-data /var/www/html \
  && chmod -R 755 /var/www/html/storage /var/www/html/bootstrap/cache

RUN rm /etc/nginx/sites-available/default
RUN rm /etc/nginx/sites-enabled/default
COPY docker/nginx.conf /etc/nginx/sites-available/default
RUN ln -s /etc/nginx/sites-available/default /etc/nginx/sites-enabled/default

RUN touch /var/log/cron.log && chown www-data:www-data /var/log/cron.log \
  && echo "* * * * * cd /var/www/html && php artisan schedule:run >> /var/log/cron.log 2>&1" | crontab -u www-data -

COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

COPY docker/start.sh /start.sh
RUN chmod +x /start.sh

EXPOSE 80

CMD ["/start.sh"]
