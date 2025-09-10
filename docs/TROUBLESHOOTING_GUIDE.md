# TPT Transport Troubleshooting Guide

This guide provides solutions to common issues and problems that may occur when using or developing with the TPT Transport platform.

## Table of Contents

1. [Quick Diagnosis](#quick-diagnosis)
2. [User-Facing Issues](#user-facing-issues)
3. [Developer Issues](#developer-issues)
4. [Deployment Issues](#deployment-issues)
5. [Performance Issues](#performance-issues)
6. [Security Issues](#security-issues)
7. [Database Issues](#database-issues)
8. [API Issues](#api-issues)
9. [Mobile App Issues](#mobile-app-issues)
10. [Payment Issues](#payment-issues)
11. [Support Resources](#support-resources)

## Quick Diagnosis

### System Health Check

Run this quick diagnostic script to identify common issues:

```bash
#!/bin/bash
# tpt-diagnostic.sh

echo "🔍 TPT Transport Diagnostic Tool"
echo "================================="

# Check services
echo "📊 Service Status:"
services=("nginx" "php8.3-fpm" "postgresql" "redis-server")
for service in "${services[@]}"; do
    if systemctl is-active --quiet "$service"; then
        echo "✅ $service: Running"
    else
        echo "❌ $service: Stopped"
    fi
done

# Check disk space
echo -e "\n💾 Disk Usage:"
df -h / | tail -1

# Check memory
echo -e "\n🧠 Memory Usage:"
free -h

# Check database connectivity
echo -e "\n🗄️ Database Connection:"
if pg_isready -h localhost -p 5432 > /dev/null 2>&1; then
    echo "✅ PostgreSQL: Connected"
else
    echo "❌ PostgreSQL: Connection failed"
fi

# Check Redis connectivity
echo -e "\n⚡ Redis Connection:"
if redis-cli ping > /dev/null 2>&1; then
    echo "✅ Redis: Connected"
else
    echo "❌ Redis: Connection failed"
fi

# Check application health
echo -e "\n🏥 Application Health:"
if curl -f -s http://localhost/api/health > /dev/null 2>&1; then
    echo "✅ API: Healthy"
else
    echo "❌ API: Unhealthy"
fi

echo -e "\n📝 Recent Logs:"
tail -10 /var/log/tpt-transport/backend.log
```

### Log Analysis

Common log locations:
- **Application logs**: `/var/log/tpt-transport/backend.log`
- **Nginx logs**: `/var/log/nginx/error.log`
- **PHP logs**: `/var/log/php8.3-fpm.log`
- **PostgreSQL logs**: `/var/log/postgresql/postgresql-15-main.log`
- **Redis logs**: `/var/log/redis/redis-server.log`

## User-Facing Issues

### "Unable to Start Trip"

#### Symptoms
- QR code won't generate
- "Insufficient balance" error
- Location services not working

#### Solutions

1. **Check Account Balance:**
   ```bash
   # Verify user balance in database
   psql -d tpt_transport_prod -c "SELECT balance FROM users WHERE id = $USER_ID;"
   ```

2. **Verify Location Permissions:**
   - iOS: Settings → Privacy → Location Services → TPT Transport
   - Android: Settings → Apps → TPT Transport → Permissions → Location

3. **Clear App Cache:**
   - iOS: Settings → General → iPhone Storage → TPT Transport → Offload App
   - Android: Settings → Apps → TPT Transport → Storage → Clear Cache

4. **Check GPS Signal:**
   - Ensure GPS is enabled
   - Try moving to an open area
   - Restart location services

### "QR Code Not Scanning"

#### Symptoms
- Driver cannot scan passenger's QR code
- "Invalid QR code" error
- Scanning takes too long

#### Solutions

1. **Check QR Code Validity:**
   ```bash
   # Verify QR code in database
   psql -d tpt_transport_prod -c "SELECT * FROM trips WHERE qr_code = '$QR_CODE';"
   ```

2. **Camera Permissions:**
   - Ensure camera access is granted
   - Clean camera lens
   - Try different lighting conditions

3. **QR Code Format Issues:**
   - Ensure QR code is not damaged
   - Try regenerating QR code
   - Check for glare or reflections

4. **Device Compatibility:**
   - Some older devices may have camera limitations
   - Try using a different device
   - Update device OS to latest version

### "Payment Failed"

#### Symptoms
- Card declined
- Insufficient funds error
- Payment gateway timeout

#### Solutions

1. **Verify Card Details:**
   - Check card number, expiry, CVV
   - Ensure card is not expired
   - Verify billing address

2. **Check Account Status:**
   ```bash
   # Check for payment blocks
   psql -d tpt_transport_prod -c "SELECT status, blocked_reason FROM users WHERE id = $USER_ID;"
   ```

3. **Payment Gateway Issues:**
   - Try a different payment method
   - Contact bank for card status
   - Check for international transaction blocks

4. **Network Connectivity:**
   - Ensure stable internet connection
   - Try switching between WiFi and mobile data
   - Disable VPN if active

### "App Not Loading"

#### Symptoms
- White screen on app launch
- App crashes immediately
- "Connection failed" error

#### Solutions

1. **Check Network Connectivity:**
   ```bash
   # Test internet connection
   ping -c 4 google.com
   ```

2. **Clear App Data:**
   - iOS: Settings → General → iPhone Storage → TPT Transport → Delete App
   - Android: Settings → Apps → TPT Transport → Storage → Clear Storage

3. **Update App:**
   - Check for app updates in store
   - Ensure compatible OS version
   - Reinstall app if necessary

4. **Check API Status:**
   ```bash
   # Test API connectivity
   curl -I https://api.tpt-transport.com/health
   ```

## Developer Issues

### "Composer Install Fails"

#### Symptoms
- Dependency resolution fails
- PHP version compatibility issues
- Memory limit exceeded

#### Solutions

1. **Check PHP Version:**
   ```bash
   php --version
   # Should be PHP 8.3+
   ```

2. **Increase Memory Limit:**
   ```bash
   php -d memory_limit=2G /usr/local/bin/composer install
   ```

3. **Clear Composer Cache:**
   ```bash
   composer clear-cache
   rm -rf vendor/
   composer install
   ```

4. **Update Dependencies:**
   ```bash
   composer update --with-dependencies
   ```

### "Database Migration Fails"

#### Symptoms
- Migration script errors
- Foreign key constraint violations
- Table already exists

#### Solutions

1. **Check Migration Status:**
   ```bash
   php artisan migrate:status
   ```

2. **Rollback Failed Migration:**
   ```bash
   php artisan migrate:rollback --step=1
   ```

3. **Reset Migrations:**
   ```bash
   php artisan migrate:fresh
   ```

4. **Manual Migration:**
   ```bash
   # Check migration file
   cat database/migrations/failed_migration.php

   # Run manually
   psql -d tpt_transport_dev -f database/migrations/failed_migration.php
   ```

### "NPM Build Fails"

#### Symptoms
- JavaScript compilation errors
- Module not found
- Build timeout

#### Solutions

1. **Clear Node Modules:**
   ```bash
   rm -rf node_modules package-lock.json
   npm install
   ```

2. **Check Node Version:**
   ```bash
   node --version
   npm --version
   # Should be Node 18+, npm 8+
   ```

3. **Fix Dependencies:**
   ```bash
   npm audit fix
   npm update
   ```

4. **Increase Build Memory:**
   ```bash
   NODE_OPTIONS="--max-old-space-size=4096" npm run build
   ```

### "Git Conflicts"

#### Symptoms
- Merge conflicts during pull
- Unable to push changes
- Branch diverged

#### Solutions

1. **Resolve Conflicts:**
   ```bash
   git status
   # Edit conflicted files
   git add <resolved-files>
   git commit
   ```

2. **Rebase Instead of Merge:**
   ```bash
   git pull --rebase origin main
   ```

3. **Create Clean Branch:**
   ```bash
   git checkout main
   git pull
   git checkout -b feature/clean-branch
   # Copy changes manually
   ```

### "SSL Certificate Issues"

#### Symptoms
- HTTPS not working
- Certificate expired
- Mixed content warnings

#### Solutions

1. **Check Certificate Status:**
   ```bash
   openssl s_client -connect api.tpt-transport.com:443 -servername api.tpt-transport.com
   ```

2. **Renew Let's Encrypt:**
   ```bash
   sudo certbot renew
   sudo systemctl reload nginx
   ```

3. **Manual Certificate Installation:**
   ```bash
   # Place certificate files in /etc/ssl/certs/
   sudo cp certificate.crt /etc/ssl/certs/tpt-transport.crt
   sudo cp private.key /etc/ssl/private/tpt-transport.key
   sudo systemctl reload nginx
   ```

## Deployment Issues

### "Docker Build Fails"

#### Symptoms
- Build process stops
- Layer caching issues
- Image size too large

#### Solutions

1. **Check Docker Resources:**
   ```bash
   docker system df
   docker system prune -a
   ```

2. **Multi-stage Build Optimization:**
   ```dockerfile
   # Use multi-stage build
   FROM node:18-alpine AS builder
   WORKDIR /app
   COPY package*.json ./
   RUN npm ci --only=production

   FROM php:8.3-fpm-alpine
   COPY --from=builder /app/node_modules ./node_modules
   ```

3. **Build Arguments:**
   ```bash
   docker build --build-arg NODE_ENV=production -t tpt-transport .
   ```

### "Load Balancer Issues"

#### Symptoms
- Uneven traffic distribution
- Health check failures
- SSL termination problems

#### Solutions

1. **Check Health Endpoints:**
   ```bash
   curl -H "Host: api.tpt-transport.com" http://localhost/api/health
   ```

2. **Load Balancer Configuration:**
   ```nginx
   upstream backend {
       least_conn;
       server backend1:8000 max_fails=3 fail_timeout=30s;
       server backend2:8000 max_fails=3 fail_timeout=30s;
   }
   ```

3. **SSL Configuration:**
   ```nginx
   server {
       listen 443 ssl http2;
       server_name api.tpt-transport.com;

       ssl_certificate /etc/ssl/certs/tpt-transport.crt;
       ssl_certificate_key /etc/ssl/private/tpt-transport.key;

       location / {
           proxy_pass http://backend;
           proxy_set_header X-Forwarded-Proto https;
       }
   }
   ```

### "Database Connection Pool Exhausted"

#### Symptoms
- "Too many connections" error
- Slow database queries
- Application timeouts

#### Solutions

1. **Increase Connection Pool:**
   ```php
   // config/database.php
   'pool_size' => env('DB_POOL_SIZE', 10),
   'pool_timeout' => env('DB_POOL_TIMEOUT', 30),
   ```

2. **Optimize Queries:**
   ```sql
   -- Add missing indexes
   CREATE INDEX CONCURRENTLY idx_trips_user_status ON trips(user_id, status);

   -- Analyze query performance
   EXPLAIN (ANALYZE, BUFFERS) SELECT * FROM trips WHERE user_id = $1;
   ```

3. **Connection Monitoring:**
   ```bash
   # Check active connections
   psql -d tpt_transport_prod -c "SELECT count(*) FROM pg_stat_activity;"

   # Check connection age
   psql -d tpt_transport_prod -c "SELECT pid, age(clock_timestamp(), query_start), query FROM pg_stat_activity WHERE state = 'active';"
   ```

## Performance Issues

### "Slow API Response Times"

#### Symptoms
- API calls taking >5 seconds
- Database queries slow
- High CPU usage

#### Solutions

1. **Database Optimization:**
   ```sql
   -- Analyze slow queries
   SELECT pid, now() - pg_stat_activity.query_start AS duration, query
   FROM pg_stat_activity
   WHERE state = 'active'
   ORDER BY duration DESC;

   -- Add indexes
   CREATE INDEX CONCURRENTLY idx_trips_composite ON trips(user_id, created_at DESC, status);
   ```

2. **Caching Implementation:**
   ```php
   // Redis caching
   $cacheKey = "user:{$userId}:profile";
   $userProfile = Cache::remember($cacheKey, 3600, function () use ($userId) {
       return User::with('trips')->find($userId);
   });
   ```

3. **Query Optimization:**
   ```php
   // Use eager loading
   $users = User::with(['trips' => function ($query) {
       $query->where('status', 'completed')->latest()->limit(10);
   }])->get();

   // Paginate large datasets
   $trips = Trip::where('user_id', $userId)->paginate(20);
   ```

### "High Memory Usage"

#### Symptoms
- PHP-FPM processes consuming too much memory
- Out of memory errors
- Application restarts

#### Solutions

1. **PHP Memory Optimization:**
   ```ini
   ; php.ini
   memory_limit = 256M
   max_execution_time = 30
   max_input_time = 30
   ```

2. **Process Management:**
   ```ini
   ; /etc/php/8.3/fpm/pool.d/tpt.conf
   pm = dynamic
   pm.max_children = 50
   pm.start_servers = 5
   pm.min_spare_servers = 5
   pm.max_spare_servers = 35
   pm.process_idle_timeout = 10s
   ```

3. **Memory Leak Detection:**
   ```bash
   # Monitor memory usage
   ps aux --sort=-%mem | head -10

   # Check for memory leaks
   php -r "echo 'Memory: ' . memory_get_peak_usage(true) / 1024 / 1024 . ' MB' . PHP_EOL;"
   ```

### "High CPU Usage"

#### Symptoms
- CPU utilization >80%
- Slow response times
- System becoming unresponsive

#### Solutions

1. **Identify CPU-Intensive Processes:**
   ```bash
   top -b -n1 | head -20
   ps aux --sort=-%cpu | head -10
   ```

2. **Optimize Code:**
   ```php
   // Use generators for large datasets
   function getLargeDataset() {
       foreach (Trip::cursor() as $trip) {
           yield $trip;
       }
   }

   // Cache expensive operations
   $result = Cache::remember('expensive_operation', 3600, function () {
       return performExpensiveCalculation();
   });
   ```

3. **Database Query Optimization:**
   ```sql
   -- Use EXPLAIN to analyze queries
   EXPLAIN (ANALYZE, BUFFERS)
   SELECT t.*, u.name FROM trips t
   JOIN users u ON t.user_id = u.id
   WHERE t.created_at >= '2025-01-01';

   -- Add composite indexes
   CREATE INDEX idx_trips_user_created ON trips(user_id, created_at DESC);
   ```

## Security Issues

### "Failed Security Scans"

#### Symptoms
- Security vulnerability alerts
- Failed penetration tests
- Compliance audit failures

#### Solutions

1. **Update Dependencies:**
   ```bash
   composer update
   npm audit fix
   ```

2. **Security Headers:**
   ```nginx
   add_header X-Frame-Options "SAMEORIGIN" always;
   add_header X-Content-Type-Options "nosniff" always;
   add_header X-XSS-Protection "1; mode=block" always;
   add_header Strict-Transport-Security "max-age=31536000" always;
   ```

3. **Input Validation:**
   ```php
   $validated = $request->validate([
       'email' => 'required|email|max:255',
       'amount' => 'required|numeric|min:0|max:1000',
   ]);
   ```

### "Suspicious Activity Detected"

#### Symptoms
- Unusual login attempts
- Unexpected API calls
- Account takeover attempts

#### Solutions

1. **Enable Two-Factor Authentication:**
   ```php
   // Force 2FA for suspicious accounts
   if ($this->isSuspiciousActivity($user)) {
       $user->require_2fa = true;
       $user->save();
   }
   ```

2. **Implement Rate Limiting:**
   ```nginx
   limit_req_zone $binary_remote_addr zone=api:10m rate=10r/s;
   limit_req_zone $binary_remote_addr zone=auth:10m rate=5r/m;
   ```

3. **Monitor Security Events:**
   ```bash
   # Check failed login attempts
   grep "Failed password" /var/log/auth.log | tail -20

   # Monitor suspicious IPs
   netstat -ntu | awk '{print $5}' | cut -d: -f1 | sort | uniq -c | sort -nr | head -10
   ```

## Database Issues

### "Database Connection Lost"

#### Symptoms
- "Connection refused" errors
- Database queries failing
- Application timeouts

#### Solutions

1. **Check Database Status:**
   ```bash
   sudo systemctl status postgresql
   sudo -u postgres pg_isready
   ```

2. **Connection Pool Configuration:**
   ```php
   // config/database.php
   'connections' => [
       'pgsql' => [
           'host' => env('DB_HOST', '127.0.0.1'),
           'port' => env('DB_PORT', '5432'),
           'database' => env('DB_DATABASE', 'tpt_transport'),
           'username' => env('DB_USERNAME', 'tpt_user'),
           'password' => env('DB_PASSWORD'),
           'charset' => 'utf8',
           'pool_size' => env('DB_POOL_SIZE', 10),
           'pool_timeout' => env('DB_POOL_TIMEOUT', 30),
       ],
   ],
   ```

3. **Database Recovery:**
   ```bash
   # Restart PostgreSQL
   sudo systemctl restart postgresql

   # Check database logs
   sudo tail -f /var/log/postgresql/postgresql-15-main.log
   ```

### "Slow Database Queries"

#### Symptoms
- Queries taking >1 second
- Database CPU high
- Connection pool exhausted

#### Solutions

1. **Query Optimization:**
   ```sql
   -- Analyze query performance
   EXPLAIN (ANALYZE, BUFFERS)
   SELECT * FROM trips WHERE user_id = $1 ORDER BY created_at DESC LIMIT 20;

   -- Add appropriate indexes
   CREATE INDEX CONCURRENTLY idx_trips_user_created ON trips(user_id, created_at DESC);
   ```

2. **Database Configuration:**
   ```sql
   -- Optimize PostgreSQL settings
   ALTER SYSTEM SET shared_buffers = '256MB';
   ALTER SYSTEM SET effective_cache_size = '1GB';
   ALTER SYSTEM SET work_mem = '4MB';
   ALTER SYSTEM SET maintenance_work_mem = '64MB';
   ```

3. **Query Monitoring:**
   ```sql
   -- Find slow queries
   SELECT pid, now() - query_start as duration, query
   FROM pg_stat_activity
   WHERE state = 'active' AND now() - query_start > interval '1 second'
   ORDER BY duration DESC;
   ```

## API Issues

### "API Rate Limiting"

#### Symptoms
- 429 Too Many Requests errors
- Requests being blocked
- Service degradation

#### Solutions

1. **Implement Exponential Backoff:**
   ```javascript
   async function apiCallWithRetry(url, options, maxRetries = 3) {
     let retryCount = 0;

     while (retryCount < maxRetries) {
       try {
         const response = await fetch(url, options);

         if (response.status === 429) {
           const retryAfter = response.headers.get('Retry-After') || 1;
           await new Promise(resolve => setTimeout(resolve, retryAfter * 1000 * Math.pow(2, retryCount)));
           retryCount++;
           continue;
         }

         return response;
       } catch (error) {
         retryCount++;
         if (retryCount >= maxRetries) throw error;
       }
     }
   }
   ```

2. **Batch API Requests:**
   ```javascript
   // Instead of multiple individual requests
   const tripIds = [1, 2, 3, 4, 5];
   const batchResponse = await fetch('/api/trips/batch', {
     method: 'POST',
     body: JSON.stringify({ ids: tripIds })
   });
   ```

### "API Authentication Issues"

#### Symptoms
- 401 Unauthorized errors
- JWT token expired
- Invalid token errors

#### Solutions

1. **Token Refresh Logic:**
   ```javascript
   class AuthManager {
     async refreshToken() {
       try {
         const refreshToken = localStorage.getItem('refreshToken');
         const response = await fetch('/auth/refresh', {
           method: 'POST',
           headers: {
             'Authorization': `Bearer ${refreshToken}`
           }
         });

         if (response.ok) {
           const data = await response.json();
           localStorage.setItem('accessToken', data.token);
           return data.token;
         }
       } catch (error) {
         // Redirect to login
         window.location.href = '/login';
       }
     }

     async authenticatedFetch(url, options = {}) {
       let token = localStorage.getItem('accessToken');

       const response = await fetch(url, {
         ...options,
         headers: {
           ...options.headers,
           'Authorization': `Bearer ${token}`
         }
       });

       if (response.status === 401) {
         token = await this.refreshToken();
         return this.authenticatedFetch(url, options);
       }

       return response;
     }
   }
   ```

## Mobile App Issues

### "App Crashes on Launch"

#### Symptoms
- App closes immediately after opening
- Crash reports in device logs
- Unable to access any features

#### Solutions

1. **Check Device Compatibility:**
   - iOS: Minimum iOS 12.0
   - Android: Minimum Android 8.0 (API 26)

2. **Clear App Data:**
   ```bash
   # iOS Simulator
   xcrun simctl erase all

   # Android
   adb shell pm clear com.tpt.transport
   ```

3. **Check Crash Logs:**
   ```bash
   # iOS
   find ~/Library/Logs/DiagnosticReports -name "*TPT*" -type f

   # Android
   adb logcat | grep TPT
   ```

### "GPS Location Issues"

#### Symptoms
- Location not updating
- "Location permission denied"
- Inaccurate location data

#### Solutions

1. **Check Location Permissions:**
   ```javascript
   // Request location permission
   navigator.permissions.query({name: 'geolocation'}).then(result => {
     if (result.state === 'denied') {
       // Show permission request UI
     }
   });
   ```

2. **GPS Accuracy Settings:**
   ```javascript
   const options = {
     enableHighAccuracy: true,
     timeout: 10000,
     maximumAge: 300000
   };

   navigator.geolocation.getCurrentPosition(
     position => console.log(position),
     error => console.error(error),
     options
   );
   ```

## Payment Issues

### "Payment Gateway Errors"

#### Symptoms
- Stripe/PayPal connection failed
- Payment processing timeout
- Gateway configuration errors

#### Solutions

1. **Check Gateway Configuration:**
   ```bash
   # Verify API keys
   grep STRIPE_PUBLISHABLE_KEY .env
   grep PAYPAL_CLIENT_ID .env
   ```

2. **Test Gateway Connectivity:**
   ```php
   // Test Stripe connection
   try {
     \Stripe\Stripe::setApiKey(env('STRIPE_SECRET_KEY'));
     $balance = \Stripe\Balance::retrieve();
     echo "Stripe connection successful";
   } catch (\Exception $e) {
     echo "Stripe error: " . $e->getMessage();
   }
   ```

3. **Webhook Configuration:**
   ```bash
   # Check webhook endpoints
   curl -X POST https://api.tpt-transport.com/webhooks/stripe \
     -H "Content-Type: application/json" \
     -d '{"test": "webhook"}'
   ```

### "Refund Processing Issues"

#### Symptoms
- Refunds not processing
- Refund status stuck
- Incorrect refund amounts

#### Solutions

1. **Check Refund Status:**
   ```sql
   SELECT * FROM payments WHERE type = 'refund' AND status != 'completed';
   ```

2. **Process Stuck Refunds:**
   ```php
   $stuckRefunds = Payment::where('type', 'refund')
     ->where('status', 'pending')
     ->where('created_at', '<', now()->subHours(24))
     ->get();

   foreach ($stuckRefunds as $refund) {
     // Retry refund processing
     $this->paymentGateway->processRefund($refund);
   }
   ```

## Support Resources

### Getting Help

1. **Documentation:**
   - [API Documentation](API_DOCUMENTATION.md)
   - [User Guide](USER_GUIDE.md)
   - [Developer Guide](DEVELOPER_GUIDE.md)
   - [Deployment Guide](DEPLOYMENT_GUIDE.md)

2. **Community Support:**
   - GitHub Issues: https://github.com/tpt-transport/tpt-transport/issues
   - Stack Overflow: Tag questions with `tpt-transport`
   - Developer Forum: https://forum.tpt-transport.com

3. **Professional Support:**
   - Enterprise Support: enterprise@tpt-transport.com
   - 24/7 Emergency: emergency@tpt-transport.com
   - Training: training@tpt-transport.com

### Diagnostic Tools

#### System Information Script

```bash
#!/bin/bash
# system-info.sh

echo "=== TPT Transport System Information ==="
echo "Date: $(date)"
echo "Uptime: $(uptime)"
echo ""

echo "=== OS Information ==="
lsb_release -a
echo ""

echo "=== PHP Information ==="
php --version
echo ""

echo "=== Database Information ==="
psql --version
sudo -u postgres psql -c "SELECT version();"
echo ""

echo "=== Web Server Information ==="
nginx -v
echo ""

echo "=== Disk Usage ==="
df -h
echo ""

echo "=== Memory Usage ==="
free -h
echo ""

echo "=== Network Information ==="
ip addr show
echo ""

echo "=== Recent System Logs ==="
sudo journalctl -n 50 --since "1 hour ago"
```

#### Health Check Endpoint

```php
// routes/api.php
Route::get('/health', function () {
    $health = [
        'status' => 'healthy',
        'timestamp' => now(),
        'version' => config('app.version'),
        'checks' => []
    ];

    // Database check
    try {
        DB::connection()->getPdo();
        $health['checks']['database'] = 'ok';
    } catch (\Exception $e) {
        $health['checks']['database'] = 'error: ' . $e->getMessage();
        $health['status'] = 'unhealthy';
    }

    // Redis check
    try {
        Redis::ping();
        $health['checks']['redis'] = 'ok';
    } catch (\Exception $e) {
        $health['checks']['redis'] = 'error: ' . $e->getMessage();
        $health['status'] = 'unhealthy';
    }

    // External services check
    try {
        $response = Http::timeout(5)->get('https://api.stripe.com/v1/ping');
        $health['checks']['stripe'] = $response->successful() ? 'ok' : 'error';
    } catch (\Exception $e) {
        $health['checks']['stripe'] = 'error: ' . $e->getMessage();
    }

    $statusCode = $health['status'] === 'healthy' ? 200 : 503;
    return response()->json($health, $statusCode);
});
```

### Emergency Contacts

- **System Down**: Call
