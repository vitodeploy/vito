<VirtualHost *:80>
    DocumentRoot /var/www/vito-splash
    DirectoryIndex index.html

    <Directory /var/www/vito-splash>
        Options -Indexes +FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>

    Alias /.well-known/acme-challenge/vito/ /var/lib/vito/verify/
    <Directory /var/lib/vito/verify>
        Options -Indexes
        Require all granted
        ForceType text/plain
        Header always set Cache-Control "no-store"
    </Directory>

    Alias /.well-known/acme-challenge/ /var/www/vito-acme/.well-known/acme-challenge/
    <Directory /var/www/vito-acme/.well-known/acme-challenge>
        Require all granted
    </Directory>

    Alias /.well-known/vito/ /var/lib/vito/verify/
    <Directory /var/lib/vito/verify>
        Options -Indexes
        Require all granted
        ForceType text/plain
        Header always set Cache-Control "no-store"
    </Directory>

    Header always set X-Content-Type-Options "nosniff"
    Header always set X-Frame-Options "DENY"
    Header always set Referrer-Policy "strict-origin-when-cross-origin"
    Header always set Cache-Control "public, max-age=3600"
</VirtualHost>
