echo "Uninstalling Node.js and npm..."

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" purge -y nodejs

sudo rm -f /etc/apt/sources.list.d/nodesource.list
sudo rm -f /usr/share/keyrings/nodesource.gpg

sudo DEBIAN_FRONTEND=noninteractive apt-get -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" autoremove -y
sudo apt-get clean

if [ -d "$HOME/.nvm" ]; then
  echo "Found nvm installation. Removing..."
  rm -rf "$HOME/.nvm"

  sed -i '/nvm.sh/d' "$HOME/.bashrc" 2>/dev/null || true
  sed -i '/nvm.sh/d' "$HOME/.zshrc" 2>/dev/null || true
  sed -i '/NVM_DIR/d' "$HOME/.bashrc" 2>/dev/null || true
  sed -i '/NVM_DIR/d' "$HOME/.zshrc" 2>/dev/null || true
else
  echo "No nvm installation found."
fi

echo "Cleaning up Node.js and npm binaries from PATH..."

BIN_PATHS=(
  "/usr/local/bin/node"
  "/usr/local/bin/npm"
  "/usr/local/bin/npx"
  "/usr/bin/node"
  "/usr/bin/npm"
  "/usr/bin/npx"
  "$HOME/bin/node"
  "$HOME/bin/npm"
  "$HOME/bin/npx"
)

for bin in "${BIN_PATHS[@]}"; do
  if [ -f "$bin" ]; then
    echo "Error Removing $bin"
    sudo rm -f "$bin"
  fi
done

if command -v node >/dev/null 2>&1 || command -v npm >/dev/null 2>&1; then
  echo "Failed to remove nodejs/npm. The binaries still exist!" && exit 1
else
  echo "Node.js and npm have been successfully uninstalled."
fi

