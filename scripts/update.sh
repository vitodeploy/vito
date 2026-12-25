#!/bin/bash

echo "Updating Vito..."

cd /home/vito/vito

echo "Discarding any possible local changes..."
git reset --hard HEAD
git clean -fd

echo "Pulling changes..."
git fetch --all

INCLUDE_PATTERN='^4\.[0-9]+\.[0-9]+$'

if [[ "$1" == "--alpha" ]]; then
  INCLUDE_PATTERN='^4\.[0-9]+\.[0-9]+(-alpha-[0-9]+|-beta-[0-9]+|-rc-[0-9]+)?$'
elif [[ "$1" == "--beta" ]]; then
  INCLUDE_PATTERN='^4\.[0-9]+\.[0-9]+(-beta-[0-9]+|-rc-[0-9]+)?$'
fi

MATCHING_TAGS=$(git -c versionsort.suffix=- tag --sort=v:refname | grep -E "$INCLUDE_PATTERN")

NEW_RELEASE=$(echo "$MATCHING_TAGS" | tail -n 1)

if [[ -z "$NEW_RELEASE" ]]; then
  echo "❌ No matching tag found."
  exit 1
fi

echo "Switching to tag: $NEW_RELEASE"
git checkout "$NEW_RELEASE"
git pull origin "$NEW_RELEASE"

echo "Installing composer dependencies..."
composer install --no-dev

echo "Running migrations..."
php artisan migrate --force

echo "Optimizing..."
php artisan optimize:clear
php artisan optimize

echo "Restarting workers..."
sudo supervisorctl restart worker:*
sudo supervisorctl restart websocket 2>/dev/null || true

bash scripts/post-update.sh

echo "✅ Vito updated successfully to $NEW_RELEASE! 🎉"
