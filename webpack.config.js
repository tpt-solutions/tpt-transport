const path = require('path');
const TerserPlugin = require('terser-webpack-plugin');
const CompressionPlugin = require('compression-webpack-plugin');
const { BundleAnalyzerPlugin } = require('webpack-bundle-analyzer');

module.exports = (env, argv) => {
  const isProduction = argv.mode === 'production';
  const isAnalyze = env && env.analyze;

  return {
    mode: isProduction ? 'production' : 'development',
    entry: {
      // Main app bundle
      app: './frontend/passenger/js/app.js',

      // Feature-based code splitting
      authentication: './frontend/passenger/js/auth.js',
      tripManagement: './frontend/passenger/js/trip-management.js',
      payment: './frontend/passenger/js/payment.js',
      notifications: './frontend/passenger/js/notifications.js',
      geolocation: './frontend/passenger/js/geolocation.js',
      qrScanner: './frontend/passenger/js/qr-scanner.js',
      performance: './frontend/passenger/js/performance.js',
      deviceFingerprint: './frontend/passenger/js/device-fingerprint.js',

      // Vendor libraries (for better caching)
      vendor: [
        // Add any large vendor libraries here
      ],

      // Watch app specific
      watchApp: './frontend/passenger/js/watch-app.js',
      wearOSApp: './frontend/passenger/js/wear-os-app.js'
    },

    output: {
      path: path.resolve(__dirname, 'frontend/passenger/dist'),
      filename: isProduction ? '[name].[contenthash].js' : '[name].js',
      chunkFilename: isProduction ? '[name].[contenthash].chunk.js' : '[name].chunk.js',
      publicPath: '/js/',
      clean: true
    },

    optimization: {
      splitChunks: {
        chunks: 'all',
        cacheGroups: {
          // Separate vendor chunks
          vendor: {
            test: /[\\/]node_modules[\\/]/,
            name: 'vendors',
            chunks: 'all',
            priority: 10
          },

          // Common utilities
          common: {
            name: 'common',
            minChunks: 2,
            chunks: 'all',
            priority: 5,
            enforce: true
          },

          // Large feature modules
          features: {
            test: /[\\/]js[\\/]features[\\/]/,
            name: 'features',
            chunks: 'all',
            priority: 5
          },

          // Localization files
          locales: {
            test: /[\\/]locales[\\/]/,
            name: 'locales',
            chunks: 'all',
            priority: 3
          }
        }
      },

      // Minimize bundle size
      minimize: isProduction,
      minimizer: [
        new TerserPlugin({
          terserOptions: {
            compress: {
              drop_console: isProduction,
              drop_debugger: isProduction,
              pure_funcs: isProduction ? ['console.log', 'console.info', 'console.debug'] : []
            },
            mangle: {
              safari10: true
            }
          },
          extractComments: false
        })
      ],

      // Runtime chunk for better caching
      runtimeChunk: {
        name: 'runtime'
      }
    },

    module: {
      rules: [
        {
          test: /\.js$/,
          exclude: /node_modules/,
          use: {
            loader: 'babel-loader',
            options: {
              presets: [
                ['@babel/preset-env', {
                  targets: {
                    browsers: ['> 1%', 'last 2 versions', 'not ie <= 11']
                  },
                  useBuiltIns: 'usage',
                  corejs: 3
                }]
              ],
              plugins: [
                '@babel/plugin-proposal-class-properties',
                '@babel/plugin-proposal-private-methods'
              ]
            }
          }
        },

        // Handle JSON files (for locales)
        {
          test: /\.json$/,
          type: 'json'
        },

        // Handle image files with WebP support
        {
          test: /\.(png|jpg|jpeg|gif|svg)$/,
          use: [
            {
              loader: 'file-loader',
              options: {
                name: isProduction ? '[name].[contenthash].[ext]' : '[name].[ext]',
                outputPath: 'images/',
                publicPath: '/images/'
              }
            },
            // WebP conversion for modern browsers
            {
              loader: 'webp-loader',
              options: {
                quality: 80
              }
            }
          ]
        },
        
        // Handle WebP files directly
        {
          test: /\.webp$/,
          use: {
            loader: 'file-loader',
            options: {
              name: isProduction ? '[name].[contenthash].[ext]' : '[name].[ext]',
              outputPath: 'images/',
              publicPath: '/images/'
            }
          }
        }
      ]
    },

    resolve: {
      alias: {
        '@': path.resolve(__dirname, 'frontend/passenger/js'),
        '@components': path.resolve(__dirname, 'frontend/passenger/js/components'),
        '@utils': path.resolve(__dirname, 'frontend/passenger/js/utils'),
        '@services': path.resolve(__dirname, 'frontend/passenger/js/services')
      },
      extensions: ['.js', '.json']
    },

    plugins: [
      // Compression for production
      ...(isProduction ? [
        new CompressionPlugin({
          algorithm: 'gzip',
          test: /\.(js|css|html|svg)$/,
          threshold: 10240,
          minRatio: 0.8
        })
      ] : []),

      // Bundle analyzer
      ...(isAnalyze ? [
        new BundleAnalyzerPlugin({
          analyzerMode: 'static',
          reportFilename: 'bundle-report.html',
          openAnalyzer: false
        })
      ] : [])
    ],

    devtool: isProduction ? 'source-map' : 'eval-cheap-module-source-map',

    devServer: {
      contentBase: path.join(__dirname, 'frontend/passenger'),
      compress: true,
      port: 3000,
      hot: true,
      open: true,
      historyApiFallback: true
    },

    // Performance hints
    performance: {
      hints: isProduction ? 'warning' : false,
      maxEntrypointSize: 512000, // 500KB
      maxAssetSize: 512000, // 500KB
      assetFilter: function(assetFilename) {
        return assetFilename.endsWith('.js');
      }
    },

    // Watch options for better development experience
    watchOptions: {
      ignored: /node_modules/,
      aggregateTimeout: 300,
      poll: 1000
    }
  };
};