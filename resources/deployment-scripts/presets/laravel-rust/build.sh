if [ -f Cargo.lock ]; then
  cargo build --release --locked
else
  cargo build --release
fi
# Cargo names the binary after the package. Link it as "app" so every command below and in Vito works for any name.
BIN=$(sed -n "/^\[package\]/,/^\[/s/^ *name *= *[\"']\([^\"']*\)[\"'].*/\1/p" Cargo.toml)
if [ -n "$BIN" ] && [ "$BIN" != app ] && [ "target/release/$BIN" -nt target/release/app ]; then
  ln -sfn "$BIN" target/release/app
fi
# Application releases are fresh clones that never reuse Cargo's intermediate files, which take over 1 GB each.
if [ -n "${RELEASE_PATH:-}" ]; then
  rm -rf target/release/deps target/release/build target/release/.fingerprint target/release/incremental
fi
if [ -f package.json ]; then
  if [ -f package-lock.json ] || [ -f npm-shrinkwrap.json ]; then
    npm ci
  else
    npm install
  fi
  npm run build --if-present
fi
