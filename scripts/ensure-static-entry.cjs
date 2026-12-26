const {copyFileSync, existsSync} = require('node:fs');

// Next's Windows export can omit the root route even after prerendering it.
const entry = 'out/index.html';
if (!existsSync(entry)) {
  copyFileSync('.next/server/app/index.html', entry);
}
if (!existsSync('out/index.txt') && existsSync('.next/server/app/index.rsc')) {
  copyFileSync('.next/server/app/index.rsc', 'out/index.txt');
}
