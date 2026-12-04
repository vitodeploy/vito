if [ -f Cargo.lock ]; then
  cargo build --release --locked
else
  cargo build --release
fi

mkdir -p .vito/bin
cargo metadata --no-deps --format-version 1 --locked > .vito/metadata.json
node --input-type=commonjs - <<'JS'
const fs = require('node:fs');
const path = require('node:path');
const metadata = JSON.parse(fs.readFileSync('.vito/metadata.json', 'utf8'));
const root = metadata.packages.find(pkg => pkg.manifest_path === path.join(process.cwd(), 'Cargo.toml'));
const binaries = root?.targets.filter(target => target.kind.includes('bin')) ?? [];
if (binaries.length !== 1) {
  throw new Error('Expected one binary in the root Cargo package. Edit the build and start commands to select your binary.');
}
fs.copyFileSync(path.join(metadata.target_directory, 'release', binaries[0].name), '.vito/bin/app');
fs.chmodSync('.vito/bin/app', 0o755);
console.log(`Resolved Cargo binary: ${binaries[0].name} -> .vito/bin/app`);
JS

if [ -f package.json ]; then
  if [ -f package-lock.json ] || [ -f npm-shrinkwrap.json ]; then
    npm ci --include=dev
  else
    npm install --include=dev
  fi
  npm run build
fi
