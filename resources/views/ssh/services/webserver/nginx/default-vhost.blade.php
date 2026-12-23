server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name _;

    root /var/www/vito-splash;
    index index.html;

    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    location ^~ /.well-known/vito/ {
        default_type text/plain;
        add_header Cache-Control "no-store" always;
        alias /var/lib/vito/verify/;
    }

    location ^~ /.well-known/acme-challenge/vito/ {
        default_type text/plain;
        add_header Cache-Control "no-store" always;
        alias /var/lib/vito/verify/;
    }

    location / {
        expires 1h;
        add_header Cache-Control "public, max-age=3600" always;
        try_files $uri $uri/ /index.html;
    }
}
