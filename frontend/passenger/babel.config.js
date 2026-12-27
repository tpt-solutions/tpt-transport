// Babel config used only by Jest. Under test (NODE_ENV=test, set by Jest), only the ES-module
// utilities in js/utils/ are transformed to CommonJS. The CommonJS suites (api.test.js) run
// untransformed, as before. Outside test, this config adds nothing, so the webpack build, which
// sets its own babel-loader presets in webpack.config.js, is unchanged.
module.exports = api => {
  const isTest = api.env('test');
  return {
    overrides: isTest
      ? [
          {
            test: /[\\/]js[\\/]utils[\\/]/,
            presets: [['@babel/preset-env', { targets: { node: 'current' } }]]
          }
        ]
      : []
  };
};
