const path = require('path');
const base = require('@flarum/jest-config')();

module.exports = {
  ...base,
  // Our own setup file applies core's Mithril patches (patchMithril), which
  // @flarum/jest-config's does not.
  setupFilesAfterEnv: [path.resolve(__dirname, 'tests/setup-env.js')],
  // Core's source is compiled from vendor/, outside this package, so its own
  // imports (clsx, focus-trap, ...) have to resolve back to node_modules here.
  modulePaths: [path.resolve(__dirname, 'node_modules'), path.resolve(path.dirname(require.resolve('@flarum/jest-config')), '../..')],
  // Ensure vendor/ TS files are transformed. @flarum/jest-config ships its
  // matchers as TypeScript, so it has to be transformed too.
  transformIgnorePatterns: ['/node_modules/(?!(?:\\.pnpm/|@flarum/jest-config/))'],
};
