# A site keeps the Cargo.lock of its last build, so only a committed one can be held to.
if git ls-files --error-unmatch Cargo.lock > /dev/null 2>&1; then
  cargo build --release --locked
else
  cargo build --release
fi
# Cargo names the binary after the package or its [[bin]]. Link the one built from src/main.rs as "app", so every command below and in Vito works for any name.
BUILT=$(cargo build --release --message-format=json 2> /dev/null | sed -n 's|.*"src_path":"\([^"]*\)".*"executable":"\([^"]*\)".*|\1 \2|p')
BIN=$(printf '%s\n' "$BUILT" | sed -n 's|.*/src/main\.rs ||p')
if [ ! -f "$BIN" ]; then
  # Without this, a site would keep starting the app of an earlier build.
  printf '%s\n' "$BUILT" | grep -q " $(pwd -P)/target/release/app$" || rm -f target/release/app
elif ! [ "$BIN" -ef target/release/app ]; then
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
