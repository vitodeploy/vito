echo "Running post-update script..."

echo "Removing legacy plugins..."
rm -rf storage/plugins/*/

echo "Updating the SSH key of the instance..."
php artisan ssh-key:generate --upgrade
