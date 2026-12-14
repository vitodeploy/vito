if [ -f Cargo.lock ]; then
  cargo build --release --locked
else
  cargo build --release
fi
if [ -f package.json ]; then
  if [ -f package-lock.json ] || [ -f npm-shrinkwrap.json ]; then
    npm ci
  else
    npm install
  fi
  npm run build --if-present
fi
