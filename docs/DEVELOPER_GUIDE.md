# TPT Transport Developer Guide

## Overview

This guide provides comprehensive documentation for developers who want to integrate with or extend the TPT Transport platform. Whether you're building third-party applications, creating custom integrations, or contributing to the core platform, this guide will help you get started.

## Table of Contents

1. [Getting Started](#getting-started)
2. [API Integration](#api-integration)
3. [SDKs and Libraries](#sdks-and-libraries)
4. [Webhooks](#webhooks)
5. [Authentication](#authentication)
6. [Rate Limiting](#rate-limiting)
7. [Error Handling](#error-handling)
8. [Testing](#testing)
9. [Contributing](#contributing)
10. [Deployment](#deployment)
11. [Troubleshooting](#troubleshooting)

## Getting Started

### Prerequisites

Before you begin development, ensure you have:

- **PHP 8.4+** for backend development
- **Node.js 18+** for frontend development
- **PostgreSQL 13+** for database
- **Composer** for PHP dependency management
- **Git** for version control
- **Docker** (optional, for containerized development)

### Development Environment Setup

#### Option 1: Docker Development

1. **Clone the repository:**
   ```bash
   git clone https://github.com/tpt-transport/tpt-transport.git
   cd tpt-transport
   ```

2. **Start development environment:**
   ```bash
   docker-compose up -d
   ```

3. **Run database migrations:**
   ```bash
   docker-compose exec backend php setup.php
   ```

4. **Access the application:**
   - Frontend: http://localhost:3000
   - Backend API: http://localhost:8000
   - Admin Panel: http://localhost:8080

#### Option 2: Local Development

1. **Install dependencies:**
   ```bash
   # Backend
   cd backend
   composer install

   # Frontend
   cd ../frontend/passenger
   npm install
   ```

2. **Set up environment:**
   ```bash
   # Copy environment files
   cp backend/config/config.example.php backend/config/config.php
   cp frontend/passenger/.env.example frontend/passenger/.env
   ```

3. **Configure database:**
   ```bash
   # Create PostgreSQL database
   createdb tpt_transport_dev

   # Run migrations
   php backend/setup.php
   ```

4. **Start development servers:**
   ```bash
   # Backend (in one terminal)
   cd backend
   php -S localhost:8000

   # Frontend (in another terminal)
   cd frontend/passenger
   npm start
   ```

### Project Structure

```
tpt-transport/
├── backend/                 # PHP API backend
│   ├── src/
│   │   ├── Api/            # API controllers
│   │   ├── Core/           # Core business logic
│   │   ├── Models/         # Data models
│   │   └── Middleware/     # HTTP middleware
│   ├── config/             # Configuration files
│   ├── tests/              # Backend tests
│   └── composer.json       # PHP dependencies
├── frontend/               # Frontend applications
│   ├── passenger/          # Passenger PWA
│   └── driver/             # Driver PWA
├── admin/                  # Admin panel
├── database/               # Database schema and migrations
├── docs/                   # Documentation
├── tests/                  # Integration tests
├── scripts/                # Deployment and utility scripts
└── docker-compose.yml      # Docker configuration
```

## API Integration

### Base URLs

- **Production**: `https://api.tpt-transport.com/v1`
- **Sandbox**: `https://sandbox-api.tpt-transport.com/v1`
- **Development**: `http://localhost:8000/v1`

### Authentication

All API requests require JWT authentication:

```javascript
const headers = {
  'Authorization': `Bearer ${jwtToken}`,
  'Content-Type': 'application/json'
};
```

#### Obtaining JWT Tokens

```javascript
// Login
const response = await fetch('/auth/login', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({
    email: 'user@example.com',
    password: 'password123'
  })
});

const { token } = await response.json();
```

### Common Integration Patterns

#### User Management Integration

```javascript
class TPTUserManager {
  constructor(apiKey, baseUrl = 'https://api.tpt-transport.com/v1') {
    this.apiKey = apiKey;
    this.baseUrl = baseUrl;
    this.token = null;
  }

  async authenticate(email, password) {
    const response = await fetch(`${this.baseUrl}/auth/login`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ email, password })
    });

    const data = await response.json();
    this.token = data.token;
    return data;
  }

  async getUserProfile() {
    const response = await fetch(`${this.baseUrl}/user/profile`, {
      headers: {
        'Authorization': `Bearer ${this.token}`,
        'Content-Type': 'application/json'
      }
    });

    return response.json();
  }

  async createTrip(tripData) {
    const response = await fetch(`${this.baseUrl}/trips`, {
      method: 'POST',
      headers: {
        'Authorization': `Bearer ${this.token}`,
        'Content-Type': 'application/json'
      },
      body: JSON.stringify(tripData)
    });

    return response.json();
  }
}
```

#### Payment Integration

```javascript
class TPTPaymentManager {
  constructor(apiKey, baseUrl = 'https://api.tpt-transport.com/v1') {
    this.apiKey = apiKey;
    this.baseUrl = baseUrl;
    this.token = null;
  }

  async addFunds(amount, paymentMethod) {
    const response = await fetch(`${this.baseUrl}/payments`, {
      method: 'POST',
      headers: {
        'Authorization': `Bearer ${this.token}`,
        'Content-Type': 'application/json'
      },
      body: JSON.stringify({
        amount,
        currency: 'USD',
        payment_method: paymentMethod,
        description: 'Account funding'
      })
    });

    return response.json();
  }

  async getBalance() {
    const response = await fetch(`${this.baseUrl}/payments/balance`, {
      headers: {
        'Authorization': `Bearer ${this.token}`,
        'Content-Type': 'application/json'
      }
    });

    return response.json();
  }

  async getTransactionHistory(limit = 20, offset = 0) {
    const params = new URLSearchParams({ limit, offset });
    const response = await fetch(`${this.baseUrl}/payments/history?${params}`, {
      headers: {
        'Authorization': `Bearer ${this.token}`,
        'Content-Type': 'application/json'
      }
    });

    return response.json();
  }
}
```

#### Trip Management Integration

```javascript
class TPTTripManager {
  constructor(apiKey, baseUrl = 'https://api.tpt-transport.com/v1') {
    this.apiKey = apiKey;
    this.baseUrl = baseUrl;
    this.token = null;
  }

  async createTrip(startLocation, routeId, transportType) {
    const response = await fetch(`${this.baseUrl}/trips`, {
      method: 'POST',
      headers: {
        'Authorization': `Bearer ${this.token}`,
        'Content-Type': 'application/json'
      },
      body: JSON.stringify({
        start_location: startLocation,
        route_id: routeId,
        transport_type: transportType
      })
    });

    return response.json();
  }

  async getTripQRCode(tripId) {
    const response = await fetch(`${this.baseUrl}/trips/${tripId}/qr`, {
      headers: {
        'Authorization': `Bearer ${this.token}`,
        'Content-Type': 'application/json'
      }
    });

    return response.json();
  }

  async completeTrip(tripId, endLocation) {
    const response = await fetch(`${this.baseUrl}/trips/${tripId}/complete`, {
      method: 'PUT',
      headers: {
        'Authorization': `Bearer ${this.token}`,
        'Content-Type': 'application/json'
      },
      body: JSON.stringify({
        end_location: endLocation,
        checkout_method: 'qr_code'
      })
    });

    return response.json();
  }

  async getTripHistory(limit = 20, offset = 0) {
    const params = new URLSearchParams({ limit, offset });
    const response = await fetch(`${this.baseUrl}/trips?${params}`, {
      headers: {
        'Authorization': `Bearer ${this.token}`,
        'Content-Type': 'application/json'
      }
    });

    return response.json();
  }
}
```

## SDKs and Libraries

### JavaScript SDK

#### Installation

```bash
npm install @tpt-transport/sdk
# or
yarn add @tpt-transport/sdk
```

#### Usage

```javascript
import { TPTTransport } from '@tpt-transport/sdk';

const client = new TPTTransport({
  apiKey: 'your-api-key',
  baseUrl: 'https://api.tpt-transport.com/v1'
});

// Authenticate
const token = await client.auth.login('user@example.com', 'password');

// Create trip
const trip = await client.trips.create({
  startLocation: { lat: 40.7128, lng: -74.0060 },
  routeId: 1,
  transportType: 'bus'
});

// Get QR code
const qrCode = await client.trips.getQRCode(trip.id);

// Monitor trip status
client.trips.onStatusChange(trip.id, (status) => {
  console.log('Trip status changed:', status);
});
```

### PHP SDK

#### Installation

```bash
composer require tpt-transport/sdk
```

#### Usage

```php
use TPTTransport\Client;

$client = new Client([
    'api_key' => 'your-api-key',
    'base_url' => 'https://api.tpt-transport.com/v1'
]);

// Authenticate
$token = $client->auth()->login('user@example.com', 'password');

// Create trip
$trip = $client->trips()->create([
    'start_location' => ['lat' => 40.7128, 'lng' => -74.0060],
    'route_id' => 1,
    'transport_type' => 'bus'
]);

// Get QR code
$qrCode = $client->trips()->getQRCode($trip['id']);

// Handle webhooks
$client->webhooks()->handle(function($event) {
    switch($event['type']) {
        case 'trip.completed':
            // Handle trip completion
            break;
        case 'payment.succeeded':
            // Handle successful payment
            break;
    }
});
```

### Python SDK

#### Installation

```bash
pip install tpt-transport-sdk
```

#### Usage

```python
from tpt_transport import TPTClient

client = TPTClient(
    api_key='your-api-key',
    base_url='https://api.tpt-transport.com/v1'
)

# Authenticate
token = client.auth.login('user@example.com', 'password')

# Create trip
trip = client.trips.create({
    'start_location': {'lat': 40.7128, 'lng': -74.0060},
    'route_id': 1,
    'transport_type': 'bus'
})

# Get QR code
qr_code = client.trips.get_qr_code(trip['id'])

# Real-time updates
@client.on('trip.status_changed')
def handle_trip_status(data):
    print(f"Trip {data['trip_id']} status: {data['status']}")
```

## Webhooks

### Setting Up Webhooks

1. **Register webhook endpoint:**
   ```javascript
   const response = await fetch('/webhooks/register', {
     method: 'POST',
     headers: {
       'Authorization': `Bearer ${token}`,
       'Content-Type': 'application/json'
     },
     body: JSON.stringify({
       url: 'https://your-app.com/webhooks/tpt',
       events: ['trip.started', 'trip.completed', 'payment.succeeded'],
       secret: 'your-webhook-secret'
     })
   });
   ```

2. **Handle webhook events:**
   ```javascript
   app.post('/webhooks/tpt', (req, res) => {
     const signature = req.headers['x-tpt-signature'];
     const payload = req.body;

     // Verify webhook signature
     if (verifySignature(payload, signature, 'your-webhook-secret')) {
       handleWebhookEvent(payload);
       res.status(200).send('OK');
     } else {
       res.status(400).send('Invalid signature');
     }
   });
   ```

### Supported Events

#### Trip Events
- `trip.started` - Trip has been initiated
- `trip.completed` - Trip has been completed
- `trip.cancelled` - Trip was cancelled
- `trip.expired` - Trip QR code expired

#### Payment Events
- `payment.succeeded` - Payment was successful
- `payment.failed` - Payment failed
- `payment.refunded` - Payment was refunded
- `payment.disputed` - Payment dispute created

#### User Events
- `user.created` - New user registered
- `user.updated` - User profile updated
- `user.deleted` - User account deleted

#### Support Events
- `support.ticket.created` - Support ticket created
- `support.ticket.updated` - Support ticket updated
- `support.ticket.closed` - Support ticket closed

### Webhook Payload Examples

#### Trip Started
```json
{
  "event": "trip.started",
  "timestamp": "2025-01-15T10:30:00Z",
  "data": {
    "trip_id": 123,
    "user_id": 456,
    "start_location": {
      "lat": 40.7128,
      "lng": -74.0060
    },
    "route_id": 1,
    "transport_type": "bus",
    "fare_amount": 2.50
  }
}
```

#### Payment Succeeded
```json
{
  "event": "payment.succeeded",
  "timestamp": "2025-01-15T10:35:00Z",
  "data": {
    "payment_id": 789,
    "user_id": 456,
    "amount": 25.00,
    "currency": "USD",
    "payment_method": "credit_card",
    "transaction_id": "txn_123456789"
  }
}
```

### Webhook Security

#### Signature Verification

```javascript
function verifySignature(payload, signature, secret) {
  const expectedSignature = crypto
    .createHmac('sha256', secret)
    .update(JSON.stringify(payload))
    .digest('hex');

  return signature === `sha256=${expectedSignature}`;
}
```

#### Best Practices

1. **Always verify signatures** before processing webhooks
2. **Use HTTPS** for webhook endpoints
3. **Implement idempotency** to handle duplicate events
4. **Respond quickly** (within 5 seconds)
5. **Log all webhook events** for debugging
6. **Handle failures gracefully** with retry logic

## Authentication

### JWT Token Management

#### Token Expiration
- Access tokens expire in 1 hour
- Refresh tokens expire in 30 days
- Use refresh tokens to get new access tokens

#### Token Refresh
```javascript
async function refreshToken(refreshToken) {
  const response = await fetch('/auth/refresh', {
    method: 'POST',
    headers: {
      'Authorization': `Bearer ${refreshToken}`,
      'Content-Type': 'application/json'
    }
  });

  const data = await response.json();
  return data.token;
}
```

### Route authorization policy

Enforced in `backend/src/Api/Application.php` (the constants at the top of the class):

1. **Public controllers** (`PUBLIC_CONTROLLERS`): `index`, `health`, `auth`, `smsinbound`. `smsinbound` authenticates the provider by signature, not by token.
2. **Writes need a token.** Any non-GET/HEAD/OPTIONS request to a non-public controller requires a valid token.
3. **Reads are public by default**, except for controllers in `PROTECTED_READ_CONTROLLERS` (staff, per-user, and token data), which need a token for every method. Single read actions that expose a user's own data are listed in `PROTECTED_READ_ACTIONS`.
4. **Route permissions** (`ROUTE_PERMISSIONS`): `token/*` and `rbac/*` require `system.admin`, and `simulator/*` requires `routes.simulate`. These are checked after authentication.
5. **Admin and supportadmin** rely on per-action permission checks inside the controller.

Status: the policy is not yet default-deny. Any controller not listed above is open for GET. Moving to default-deny needs a full inventory of actions and the permission each one requires.

### API Key Authentication

For server-to-server integrations:

```javascript
const headers = {
  'X-API-Key': 'your-api-key',
  'Content-Type': 'application/json'
};
```

### OAuth 2.0 Integration

TPT Transport supports OAuth 2.0 for third-party integrations:

```javascript
// Authorization Code Flow
const authUrl = `https://api.tpt-transport.com/oauth/authorize?` +
  `client_id=${clientId}&` +
  `redirect_uri=${redirectUri}&` +
  `scope=trips:read,payments:write&` +
  `response_type=code`;

window.location.href = authUrl;
```

## Rate Limiting

### Rate Limits

- **Authenticated requests**: 1000 requests per hour
- **Unauthenticated requests**: 100 requests per hour
- **File uploads**: 10 uploads per hour
- **Webhook deliveries**: 1000 deliveries per hour

### Rate Limit Headers

```http
X-RateLimit-Limit: 1000
X-RateLimit-Remaining: 999
X-RateLimit-Reset: 1640995200
X-RateLimit-Retry-After: 3600
```

### Handling Rate Limits

```javascript
async function makeRequest(url, options = {}) {
  const response = await fetch(url, options);

  if (response.status === 429) {
    const retryAfter = response.headers.get('X-RateLimit-Retry-After');
    const resetTime = response.headers.get('X-RateLimit-Reset');

    // Wait and retry
    await new Promise(resolve => setTimeout(resolve, retryAfter * 1000));
    return makeRequest(url, options);
  }

  return response;
}
```

### Rate Limit Best Practices

1. **Implement exponential backoff** for retries
2. **Cache responses** when possible
3. **Use batch operations** for multiple requests
4. **Monitor rate limit usage** in your application
5. **Plan for rate limit increases** as your usage grows

## Error Handling

### HTTP Status Codes

- **200 OK** - Request successful
- **201 Created** - Resource created successfully
- **400 Bad Request** - Invalid request data
- **401 Unauthorized** - Authentication required
- **403 Forbidden** - Insufficient permissions
- **404 Not Found** - Resource not found
- **409 Conflict** - Resource conflict
- **422 Unprocessable Entity** - Validation errors
- **429 Too Many Requests** - Rate limit exceeded
- **500 Internal Server Error** - Server error

### Error Response Format

```json
{
  "success": false,
  "error": {
    "code": "VALIDATION_ERROR",
    "message": "The given data was invalid.",
    "details": {
      "email": ["The email field is required."],
      "password": ["The password must be at least 8 characters."]
    }
  }
}
```

### Common Error Codes

- `VALIDATION_ERROR` - Invalid input data
- `UNAUTHORIZED` - Authentication failed
- `FORBIDDEN` - Permission denied
- `NOT_FOUND` - Resource doesn't exist
- `CONFLICT` - Resource already exists
- `RATE_LIMITED` - Too many requests
- `INTERNAL_ERROR` - Server error

### Error Handling Best Practices

```javascript
async function handleApiCall(url, options = {}) {
  try {
    const response = await fetch(url, options);
    const data = await response.json();

    if (!response.ok) {
      throw new TPTError(data.error);
    }

    return data;
  } catch (error) {
    if (error instanceof TPTError) {
      // Handle TPT-specific errors
      switch (error.code) {
        case 'VALIDATION_ERROR':
          // Show validation errors to user
          break;
        case 'RATE_LIMITED':
          // Implement backoff strategy
          break;
        default:
          // Handle other errors
          break;
      }
    } else {
      // Handle network errors
      console.error('Network error:', error);
    }
  }
}

class TPTError extends Error {
  constructor(error) {
    super(error.message);
    this.code = error.code;
    this.details = error.details;
  }
}
```

## Testing

### Unit Testing

#### Backend Testing (PHP)

```bash
# Run all tests
vendor/bin/phpunit

# Run specific test
vendor/bin/phpunit tests/Unit/Core/FareEngineTest.php

# Run with coverage
vendor/bin/phpunit --coverage-html coverage/
```

#### Frontend Testing (JavaScript)

```bash
# Run all tests
npm test

# Run with coverage
npm run test:coverage

# Run specific test
npm test -- --testNamePattern="TripManager"
```

### Integration Testing

#### API Integration Tests

```javascript
describe('Trip API Integration', () => {
  let authToken;
  let testTrip;

  beforeAll(async () => {
    // Authenticate test user
    const authResponse = await request(app)
      .post('/auth/login')
      .send({
        email: 'test@example.com',
        password: 'password123'
      });

    authToken = authResponse.body.token;
  });

  test('should create a new trip', async () => {
    const response = await request(app)
      .post('/trips')
      .set('Authorization', `Bearer ${authToken}`)
      .send({
        start_location: { lat: 40.7128, lng: -74.0060 },
        route_id: 1,
        transport_type: 'bus'
      });

    expect(response.status).toBe(201);
    expect(response.body.data.trip).toHaveProperty('id');
    testTrip = response.body.data.trip;
  });

  test('should get trip QR code', async () => {
    const response = await request(app)
      .get(`/trips/${testTrip.id}/qr`)
      .set('Authorization', `Bearer ${authToken}`);

    expect(response.status).toBe(200);
    expect(response.body.data).toHaveProperty('qr_code');
  });
});
```

### End-to-End Testing

#### Using Cypress for E2E Tests

```javascript
describe('Complete User Journey', () => {
  it('should complete full trip flow', () => {
    // Visit app
    cy.visit('http://localhost:3000');

    // Register user
    cy.get('[data-cy=register-button]').click();
    cy.get('[data-cy=email-input]').type('test@example.com');
    cy.get('[data-cy=password-input]').type('password123');
    cy.get('[data-cy=register-submit]').click();

    // Verify email (mock)
    cy.get('[data-cy=email-verification]').should('be.visible');

    // Add funds
    cy.get('[data-cy=wallet-tab]').click();
    cy.get('[data-cy=add-funds-button]').click();
    cy.get('[data-cy=amount-input]').type('25.00');
    cy.get('[data-cy=add-funds-submit]').click();

    // Create trip
    cy.get('[data-cy=create-trip-button]').click();
    cy.get('[data-cy=route-selector]').select('Downtown Express');
    cy.get('[data-cy=start-trip-button]').click();

    // Verify QR code display
    cy.get('[data-cy=qr-code]').should('be.visible');

    // Complete trip
    cy.get('[data-cy=end-trip-button]').click();
    cy.get('[data-cy=confirm-completion]').click();

    // Verify completion
    cy.get('[data-cy=trip-completed]').should('be.visible');
  });
});
```

### Load Testing

#### Using Artillery for Load Testing

```yaml
# load-test.yml
config:
  target: 'https://api.tpt-transport.com/v1'
  phases:
    - duration: 60
      arrivalRate: 10
      name: "Warm up"
    - duration: 120
      arrivalRate: 50
      name: "Load test"
    - duration: 60
      arrivalRate: 100
      name: "Stress test"

scenarios:
  - name: "Create and complete trip"
    weight: 70
    flow:
      - post:
          url: "/auth/login"
          json:
            email: "loadtest{{ $randomInt }}@example.com"
            password: "password123"
          capture:
            json: "$.token"
            as: "token"
      - post:
          url: "/trips"
          headers:
            Authorization: "Bearer {{ token }}"
          json:
            start_location: { lat: 40.7128, lng: -74.0060 }
            route_id: 1
            transport_type: "bus"
          capture:
            json: "$.data.trip.id"
            as: "tripId"
      - put:
          url: "/trips/{{ tripId }}/complete"
          headers:
            Authorization: "Bearer {{ token }}"
          json:
            end_location: { lat: 40.7589, lng: -73.9851 }
            checkout_method: "qr_code"
```

## Contributing

### Development Workflow

1. **Fork the repository**
2. **Create a feature branch:**
   ```bash
   git checkout -b feature/your-feature-name
   ```

3. **Make your changes**
4. **Write tests** for your changes
5. **Run the test suite:**
   ```bash
   # Backend tests
   cd backend && composer test

   # Frontend tests
   cd frontend/passenger && npm test

   # Integration tests
   cd tests && phpunit
   ```

6. **Commit your changes:**
   ```bash
   git commit -m "Add feature: your feature description"
   ```

7. **Push to your fork:**
   ```bash
   git push origin feature/your-feature-name
   ```

8. **Create a Pull Request**

### Code Standards

#### PHP Code Standards

```php
<?php

namespace App\Api\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Models\User;

/**
 * User Controller
 *
 * Handles user-related API operations
 */
class UserController
{
    /**
     * Get user profile
     *
     * @param Request $request
     * @return Response
     */
    public function profile(Request $request): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $user = User::find($userId);

            if (!$user) {
                return Response::json([
                    'success' => false,
                    'error' => [
                        'code' => 'NOT_FOUND',
                        'message' => 'User not found'
                    ]
                ], 404);
            }

            return Response::json([
                'success' => true,
                'data' => [
                    'user' => $user->toArray()
                ]
            ]);

        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => [
                    'code' => 'INTERNAL_ERROR',
                    'message' => 'An error occurred'
                ]
            ], 500);
        }
    }
}
```

#### JavaScript Code Standards

```javascript
/**
 * Trip Manager
 * Handles trip-related operations
 */
class TripManager {
  /**
   * Create a new trip
   * @param {Object} tripData - Trip data
   * @returns {Promise<Object>} Trip object
   */
  async createTrip(tripData) {
    try {
      const response = await this.apiClient.post('/trips', tripData);

      if (!response.success) {
        throw new Error(response.error.message);
      }

      return response.data.trip;
    } catch (error) {
      console.error('Failed to create trip:', error);
      throw error;
    }
  }

  /**
   * Get trip QR code
   * @param {number} tripId - Trip ID
   * @returns {Promise<string>} QR code data URL
   */
  async getTripQRCode(tripId) {
    const response = await this.apiClient.get(`/trips/${tripId}/qr`);

    if (!response.success) {
      throw new Error(response.error.message);
    }

    return response.data.qr_code;
  }
}

export default TripManager;
```

### Commit Message Guidelines

```
type(scope): description

[optional body]

[optional footer]
```

#### Types:
- `feat`: New feature
- `fix`: Bug fix
- `docs`: Documentation changes
- `style`: Code style changes
- `refactor`: Code refactoring
- `test`: Test additions/modifications
- `chore`: Maintenance tasks

#### Examples:
```
feat(trips): add QR code generation for trips
fix(auth): resolve JWT token refresh issue
docs(api): update authentication documentation
test(payments): add integration tests for payment processing
```

## Deployment

### Environment Configuration

#### Production Environment Variables

```bash
# Database
DB_HOST=production-db.tpt-transport.com
DB_PORT=5432
DB_NAME=tpt_transport_prod
DB_USER=tpt_prod_user
DB_PASSWORD=secure_password

# JWT
JWT_SECRET=your-production-jwt-secret
JWT_ISSUER=https://api.tpt-transport.com
JWT_AUDIENCE=tpt-transport-api

# Payment Gateways
STRIPE_PUBLISHABLE_KEY=pk_live_...
STRIPE_SECRET_KEY=sk_live_...
PAYPAL_CLIENT_ID=your_paypal_client_id
PAYPAL_CLIENT_SECRET=your_paypal_client_secret

# External Services
REDIS_URL=redis://production-redis.tpt-transport.com:6379
ELASTICSEARCH_URL=https://production-es.tpt-transport.com:9200

# Email
SMTP_HOST=smtp.sendgrid.net
SMTP_PORT=587
SMTP_USER=apikey
SMTP_PASSWORD=your_sendgrid_api_key

# Monitoring
SENTRY_DSN=https://your-sentry-dsn@sentry.io/project-id
NEW_RELIC_LICENSE_KEY=your_new_relic_key
```

### Docker Deployment

#### Production Docker Compose

```yaml
version: '3.8'

services:
  app:
    image: tpt-transport/backend:latest
    environment:
      - APP_ENV=production
      - DB_HOST=db
      - REDIS_HOST=redis
    depends_on:
      - db
      - redis
    volumes:
      - ./storage:/app/storage
    networks:
      - tpt-network

  db:
    image: postgres:15
    environment:
      - POSTGRES_DB=tpt_transport_prod
      - POSTGRES_USER=tpt_prod_user
      - POSTGRES_PASSWORD=secure_password
    volumes:
      - postgres_data:/var/lib/postgresql/data
    networks:
      - tpt-network

  redis:
    image: redis:7-alpine
    volumes:
      - redis_data:/data
    networks:
      - tpt-network

  nginx:
    image: nginx:alpine
    ports:
      - "80:80"
      - "443:443"
    volumes:
      - ./nginx.conf:/etc/nginx/nginx.conf
      - ./ssl:/etc/ssl/certs
    depends_on:
      - app
    networks:
      - tpt-network

volumes:
  postgres_data:
  redis_data:

networks:
  tpt-network:
    driver: bridge
```

### CI/CD Pipeline

#### GitHub Actions Workflow

```yaml
name: Deploy to Production

on:
  push:
    branches: [ main ]

jobs:
  test:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v3

      - name: Setup PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          extensions: pdo, pdo_pgsql

      - name: Install dependencies
        run: composer install --no-progress --prefer-dist --optimize-autoloader

      - name: Run tests
        run: vendor/bin/phpunit --coverage-text

  build:
    needs: test
    runs-on: ubuntu-latest
    steps:
      - name: Build Docker image
        run: docker build -t tpt-transport/backend:${{ github.sha }} .

      - name: Push to registry
        run: |
          echo ${{ secrets.DOCKER_PASSWORD }} | docker login -u ${{ secrets.DOCKER_USERNAME }} --password-stdin
          docker push tpt-transport/backend:${{ github.sha }}

  deploy:
    needs: build
    runs-on: ubuntu-latest
    steps:
      - name: Deploy to production
        run: |
          ssh user@production-server << EOF
            docker pull tpt-transport/backend:${{ github.sha }}
            docker-compose up -d app
            docker-compose exec -T app php artisan migrate --force
          EOF
```

### Monitoring and Logging

#### Application Monitoring

```php
// Sentry error tracking
\Sentry\init([
    'dsn' => env('SENTRY_DSN'),
    'environment' => env('APP_ENV'),
    'release' => env('APP_VERSION'),
]);
```

#### Performance Monitoring

```php
// New Relic APM
if (extension_loaded('newrelic')) {
    newrelic_set_appname('TPT Transport API');
    newrelic_capture_params();
}
```

#### Health Checks

```php
// Health check endpoint
Route::get('/health', function () {
    try {
        // Check database connection
        DB::connection()->getPdo();

        // Check Redis connection
        Redis::ping();

        // Check external services
        $response = Http::timeout(5)->get('https://api.stripe.com/v1/ping');

        return response()->json([
            'status' => 'healthy',
            'timestamp' => now(),
            'services' => [
                'database' => 'ok',
                'redis' => 'ok',
                'stripe' => $response->successful() ? 'ok' : 'error'
            ]
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'status' => 'unhealthy',
            'error' => $e->getMessage()
        ], 503);
    }
});
```

## Troubleshooting

### Common Development Issues

#### Database Connection Issues

**Problem:** `SQLSTATE[08006] [7] could not connect to server`

**Solutions:**
1. Check PostgreSQL is running: `sudo systemctl status postgresql`
2. Verify connection string in config
3. Check firewall settings
4. Ensure correct user permissions

#### Composer Dependency Issues

**Problem:** `Package not found` or version conflicts

**Solutions:**
1. Clear Composer cache: `composer clear-cache`
2. Update lock file: `composer update`
3. Check PHP version compatibility
4. Use `--ignore-platform-reqs` for development

#### Node.js Build Issues

**Problem:** `Module not found` or build failures

**Solutions:**
1. Clear node_modules: `rm -rf node_modules && npm install`
2. Clear npm cache: `npm cache clean --force`
3. Check Node.js version compatibility
4. Update package-lock.json

#### API Authentication Issues

**Problem:** `401 Unauthorized` errors

**Solutions:**
1. Verify JWT token is valid and not expired
2. Check token format in Authorization header
3. Ensure correct API endpoints
4. Validate user permissions

#### CORS Issues

**Problem:** Browser blocking API requests

**Solutions:**
1. Add domain to CORS allowed origins
2. Include credentials in CORS configuration
3. Check preflight request handling
4. Verify HTTPS setup

### Performance Optimization

#### Database Optimization

```sql
-- Add indexes for common queries
CREATE INDEX idx_trips_user_id ON trips(user_id);
CREATE INDEX idx_trips_status ON trips(status);
CREATE INDEX idx_trips_created_at ON trips(created_at DESC);

-- Optimize slow queries
EXPLAIN ANALYZE SELECT * FROM trips WHERE user_id = $1 AND status = 'active';
```

#### Caching Strategy

```php
// Redis caching for frequently accessed data
$cacheKey = "user:{$userId}:profile";
$userProfile = Cache::remember($cacheKey, 3600, function () use ($userId) {
    return User::find($userId);
});
```

#### API Response Optimization

```php
// Use pagination for large datasets
$trips = Trip::where('user_id', $userId)
    ->orderBy('created_at', 'desc')
    ->paginate(20);

// Compress responses
return response()->json($data)->header('Content-Encoding', 'gzip');
```

### Security Best Practices

#### Input Validation

```php
$validated = $request->validate([
    'email' => 'required|email|max:255',
    'password' => 'required|min:8|max:255',
    'amount' => 'required|numeric|min:0|max:1000'
]);
```

#### SQL Injection Prevention

```php
// Use parameterized queries
$user = DB::select('SELECT * FROM users WHERE id = ?', [$userId]);

// Or Eloquent ORM
$user = User::find($userId);
```

#### XSS Prevention

```javascript
// Sanitize user input
const sanitizedInput = DOMPurify.sanitize(userInput);

// Use React's built-in XSS protection
const element = <div dangerouslySetInnerHTML={{__html: sanitizedInput}} />;
```

### Getting Help

#### Community Resources

- **GitHub Issues**: Report bugs and request features
- **Stack Overflow**: Ask technical questions with `tpt-transport` tag
- **Developer Forum**: Discuss integrations and best practices
- **Discord Community**: Real-time chat with other developers

#### Professional Support

- **Enterprise Support**: 24/7 technical assistance
- **Custom Integrations**: Professional services for complex projects
- **Training**: Developer workshops and certification programs
- **Consulting**: Architecture reviews and performance optimization

---

This developer guide provides comprehensive information for integrating with and extending the TPT Transport platform. For additional support, please visit our [Developer Portal](https://developers.tpt-transport.com) or contact our developer support team.

*Last updated: January 15, 2025*
