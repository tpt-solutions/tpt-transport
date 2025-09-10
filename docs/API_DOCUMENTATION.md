# TPT Transport API Documentation

## Overview

The TPT Transport API provides a comprehensive set of endpoints for managing public transportation services, including trip booking, payment processing, user management, and administrative functions.

## Base URL
```
https://api.tpt-transport.com/v1
```

## Authentication

All API requests require authentication using JWT tokens. Include the token in the Authorization header:

```
Authorization: Bearer <your_jwt_token>
```

### Authentication Endpoints

#### POST /auth/login
Authenticate a user and receive a JWT token.

**Request Body:**
```json
{
  "email": "user@example.com",
  "password": "password123"
}
```

**Response:**
```json
{
  "success": true,
  "data": {
    "token": "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9...",
    "user": {
      "id": 1,
      "email": "user@example.com",
      "first_name": "John",
      "last_name": "Doe"
    }
  }
}
```

#### POST /auth/register
Register a new user account.

**Request Body:**
```json
{
  "email": "user@example.com",
  "password": "password123",
  "first_name": "John",
  "last_name": "Doe",
  "phone": "+1234567890"
}
```

#### POST /auth/refresh
Refresh an expired JWT token.

**Headers:**
```
Authorization: Bearer <expired_token>
```

## User Management

### GET /user/profile
Get current user profile information.

**Response:**
```json
{
  "success": true,
  "data": {
    "user": {
      "id": 1,
      "email": "user@example.com",
      "first_name": "John",
      "last_name": "Doe",
      "phone": "+1234567890",
      "balance": 25.50,
      "status": "active"
    }
  }
}
```

### PUT /user/profile
Update user profile information.

**Request Body:**
```json
{
  "first_name": "John",
  "last_name": "Smith",
  "phone": "+1987654321"
}
```

## Trip Management

### POST /trips
Create a new trip.

**Request Body:**
```json
{
  "start_location": {
    "lat": 40.7128,
    "lng": -74.0060
  },
  "route_id": 1,
  "transport_type": "bus",
  "use_group_balance": false
}
```

**Response:**
```json
{
  "success": true,
  "data": {
    "trip": {
      "id": 123,
      "status": "active",
      "qr_code": "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAA...",
      "start_location": {
        "lat": 40.7128,
        "lng": -74.0060
      },
      "fare_amount": 2.50
    }
  }
}
```

### GET /trips
Get user's trip history.

**Query Parameters:**
- `limit` (optional): Number of trips to return (default: 20)
- `offset` (optional): Pagination offset (default: 0)
- `status` (optional): Filter by trip status

**Response:**
```json
{
  "success": true,
  "data": {
    "trips": [
      {
        "id": 123,
        "status": "completed",
        "start_location": {"lat": 40.7128, "lng": -74.0060},
        "end_location": {"lat": 40.7589, "lng": -73.9851},
        "fare_amount": 2.50,
        "created_at": "2025-01-15T10:30:00Z",
        "completed_at": "2025-01-15T11:15:00Z"
      }
    ],
    "total": 1,
    "limit": 20,
    "offset": 0
  }
}
```

### GET /trips/{id}
Get specific trip details.

**Response:**
```json
{
  "success": true,
  "data": {
    "trip": {
      "id": 123,
      "status": "active",
      "qr_code": "data:image/png;base64,...",
      "start_location": {"lat": 40.7128, "lng": -74.0060},
      "route_id": 1,
      "transport_type": "bus",
      "fare_amount": 2.50,
      "created_at": "2025-01-15T10:30:00Z"
    }
  }
}
```

### PUT /trips/{id}/complete
Complete a trip.

**Request Body:**
```json
{
  "end_location": {
    "lat": 40.7589,
    "lng": -73.9851
  },
  "checkout_method": "qr_code"
}
```

### GET /trips/{id}/qr
Get QR code for trip validation.

**Response:**
```json
{
  "success": true,
  "data": {
    "qr_code": "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAA...",
    "expires_at": "2025-01-15T11:00:00Z"
  }
}
```

## Payment Management

### GET /payments/balance
Get user's current balance.

**Response:**
```json
{
  "success": true,
  "data": {
    "balance": {
      "available": 25.50,
      "pending": 0.00,
      "currency": "USD",
      "last_updated": "2025-01-15T10:30:00Z"
    }
  }
}
```

### POST /payments
Add funds to user account.

**Request Body:**
```json
{
  "amount": 25.00,
  "currency": "USD",
  "payment_method": "credit_card",
  "description": "Account funding"
}
```

### GET /payments/history
Get payment history.

**Query Parameters:**
- `limit` (optional): Number of payments to return (default: 20)
- `offset` (optional): Pagination offset (default: 0)
- `type` (optional): Filter by payment type

**Response:**
```json
{
  "success": true,
  "data": {
    "payments": [
      {
        "id": 456,
        "amount": 25.00,
        "currency": "USD",
        "type": "credit",
        "status": "completed",
        "description": "Account funding",
        "created_at": "2025-01-15T10:30:00Z"
      }
    ],
    "total": 1
  }
}
```

### POST /payments/{id}/dispute
Create a payment dispute.

**Request Body:**
```json
{
  "reason": "Product not received",
  "description": "Detailed description of the dispute",
  "evidence": [
    {
      "type": "receipt",
      "description": "Payment receipt",
      "file_url": "https://example.com/evidence/receipt.pdf"
    }
  ]
}
```

## Group Management

### POST /groups
Create a new group.

**Request Body:**
```json
{
  "name": "Smith Family Transport",
  "description": "Family transportation sharing",
  "max_members": 5
}
```

**Response:**
```json
{
  "success": true,
  "data": {
    "group": {
      "id": 789,
      "name": "Smith Family Transport",
      "invite_code": "ABC123XYZ",
      "member_count": 1,
      "balance": 0.00
    }
  }
}
```

### GET /groups
Get user's groups.

**Response:**
```json
{
  "success": true,
  "data": {
    "groups": [
      {
        "id": 789,
        "name": "Smith Family Transport",
        "role": "owner",
        "member_count": 3,
        "balance": 50.00
      }
    ]
  }
}
```

### POST /groups/join
Join a group using invite code.

**Request Body:**
```json
{
  "invite_code": "ABC123XYZ"
}
```

### POST /groups/{id}/balance
Add funds to group balance.

**Request Body:**
```json
{
  "amount": 50.00,
  "description": "Group contribution"
}
```

### GET /groups/{id}/balance
Get group balance.

**Response:**
```json
{
  "success": true,
  "data": {
    "balance": {
      "available": 50.00,
      "pending": 0.00,
      "currency": "USD",
      "contributors": [
        {
          "user_id": 1,
          "amount": 50.00,
          "contributed_at": "2025-01-15T10:30:00Z"
        }
      ]
    }
  }
}
```

## Support System

### POST /support/tickets
Create a support ticket.

**Request Body:**
```json
{
  "subject": "Unable to complete trip",
  "description": "Detailed description of the issue",
  "category": "technical",
  "priority": "high"
}
```

### GET /support/tickets
Get user's support tickets.

**Response:**
```json
{
  "success": true,
  "data": {
    "tickets": [
      {
        "id": 101,
        "subject": "Unable to complete trip",
        "status": "open",
        "priority": "high",
        "category": "technical",
        "created_at": "2025-01-15T10:30:00Z",
        "updated_at": "2025-01-15T10:30:00Z"
      }
    ]
  }
}
```

### POST /support/tickets/{id}/messages
Add message to support ticket.

**Request Body:**
```json
{
  "message": "Additional information about the issue",
  "is_internal": false
}
```

## QR Code Management

### POST /qr/validate
Validate QR code for trip check-in/out.

**Request Body:**
```json
{
  "qr_code": "TPT123456789",
  "location": {
    "lat": 40.7128,
    "lng": -74.0060
  }
}
```

**Response:**
```json
{
  "success": true,
  "data": {
    "valid": true,
    "trip": {
      "id": 123,
      "status": "active",
      "passenger_id": 1
    },
    "action": "check_in"
  }
}
```

## Geographic Services

### GET /geographic/routes
Get available transport routes.

**Query Parameters:**
- `lat` (required): Latitude
- `lng` (required): Longitude
- `radius` (optional): Search radius in meters (default: 1000)

**Response:**
```json
{
  "success": true,
  "data": {
    "routes": [
      {
        "id": 1,
        "name": "Downtown Express",
        "transport_type": "bus",
        "stops": [
          {"id": 1, "name": "Central Station", "lat": 40.7128, "lng": -74.0060},
          {"id": 2, "name": "North Station", "lat": 40.7228, "lng": -74.0160}
        ]
      }
    ]
  }
}
```

### POST /geographic/proximity
Check proximity to transport stops.

**Request Body:**
```json
{
  "user_location": {
    "lat": 40.7128,
    "lng": -74.0060
  },
  "stops": [
    {"id": 1, "name": "Central Station", "lat": 40.7128, "lng": -74.0060}
  ],
  "threshold_meters": 50
}
```

## Privacy & GDPR

### PUT /privacy/settings
Update privacy settings.

**Request Body:**
```json
{
  "location_tracking": false,
  "data_sharing": false,
  "marketing_emails": false,
  "analytics_tracking": true
}
```

### POST /privacy/export
Request data export.

**Response:**
```json
{
  "success": true,
  "data": {
    "export_id": "export_123456",
    "status": "processing",
    "estimated_completion": "2025-01-16T10:30:00Z"
  }
}
```

### GET /privacy/export/{id}
Check export status.

**Response:**
```json
{
  "success": true,
  "data": {
    "export_id": "export_123456",
    "status": "completed",
    "download_url": "https://api.tpt-transport.com/privacy/export/export_123456/download",
    "expires_at": "2025-01-22T10:30:00Z"
  }
}
```

### DELETE /privacy/account
Delete user account (GDPR right to erasure).

**Request Body:**
```json
{
  "reason": "No longer need service",
  "confirmation": true
}
```

## Administrative Endpoints

### GET /admin/users
Get all users (Admin only).

**Query Parameters:**
- `limit` (optional): Number of users to return (default: 20)
- `offset` (optional): Pagination offset (default: 0)
- `status` (optional): Filter by user status
- `search` (optional): Search term

### GET /admin/trips
Get all trips (Admin only).

**Query Parameters:**
- `limit` (optional): Number of trips to return (default: 20)
- `offset` (optional): Pagination offset (default: 0)
- `status` (optional): Filter by trip status
- `date_from` (optional): Filter by start date
- `date_to` (optional): Filter by end date

### GET /admin/analytics
Get system analytics (Admin only).

**Query Parameters:**
- `period` (optional): Time period (default: "30days")
- `metrics` (optional): Comma-separated list of metrics

**Response:**
```json
{
  "success": true,
  "data": {
    "analytics": {
      "total_users": 1250,
      "active_users": 890,
      "total_trips": 15420,
      "total_revenue": 38750.00,
      "avg_trip_fare": 2.51,
      "period": "30days"
    }
  }
}
```

## Error Handling

All API responses follow a consistent error format:

```json
{
  "success": false,
  "error": {
    "code": "VALIDATION_ERROR",
    "message": "The given data was invalid.",
    "details": {
      "email": ["The email field is required."]
    }
  }
}
```

### Common Error Codes

- `VALIDATION_ERROR` (400): Invalid request data
- `UNAUTHORIZED` (401): Authentication required
- `FORBIDDEN` (403): Insufficient permissions
- `NOT_FOUND` (404): Resource not found
- `CONFLICT` (409): Resource conflict
- `RATE_LIMITED` (429): Too many requests
- `INTERNAL_ERROR` (500): Server error

## Rate Limiting

API requests are rate limited to prevent abuse:

- **Authenticated requests**: 1000 requests per hour
- **Unauthenticated requests**: 100 requests per hour
- **File uploads**: 10 uploads per hour

Rate limit headers are included in responses:

```
X-RateLimit-Limit: 1000
X-RateLimit-Remaining: 999
X-RateLimit-Reset: 1640995200
```

## Webhooks

The API supports webhooks for real-time notifications:

### Supported Events

- `trip.started`: Trip has been started
- `trip.completed`: Trip has been completed
- `payment.succeeded`: Payment was successful
- `payment.failed`: Payment failed
- `user.created`: New user registered
- `support.ticket.created`: Support ticket created
- `support.ticket.updated`: Support ticket updated

### Webhook Payload Example

```json
{
  "event": "trip.completed",
  "timestamp": "2025-01-15T11:15:00Z",
  "data": {
    "trip_id": 123,
    "user_id": 1,
    "fare_amount": 2.50,
    "distance_km": 8.5
  }
}
```

## SDKs and Libraries

### JavaScript SDK

```javascript
import { TPTTransport } from '@tpt-transport/sdk';

const client = new TPTTransport({
  apiKey: 'your-api-key',
  baseUrl: 'https://api.tpt-transport.com/v1'
});

// Authenticate user
const token = await client.auth.login('user@example.com', 'password');

// Create trip
const trip = await client.trips.create({
  startLocation: { lat: 40.7128, lng: -74.0060 },
  routeId: 1,
  transportType: 'bus'
});

// Get QR code
const qrCode = await client.trips.getQRCode(trip.id);
```

### PHP SDK

```php
use TPTTransport\Client;

$client = new Client([
    'api_key' => 'your-api-key',
    'base_url' => 'https://api.tpt-transport.com/v1'
]);

// Authenticate user
$token = $client->auth()->login('user@example.com', 'password');

// Create trip
$trip = $client->trips()->create([
    'start_location' => ['lat' => 40.7128, 'lng' => -74.0060],
    'route_id' => 1,
    'transport_type' => 'bus'
]);
```

## Testing

### Sandbox Environment

A sandbox environment is available for testing:

```
https://sandbox-api.tpt-transport.com/v1
```

The sandbox environment includes:
- Test payment processing (no real charges)
- Mock GPS data
- Sample user accounts
- Test QR codes

### Test Data

Sample test accounts are available in the sandbox:

- **Email**: test@example.com
- **Password**: test123
- **Balance**: $100.00

## Changelog

### Version 1.0.0 (Current)
- Initial API release
- Core trip management functionality
- Payment processing
- User management
- Group accounts
- Support system
- QR code validation
- Geographic services

## Support

For API support and questions:

- **Documentation**: https://docs.tpt-transport.com
- **API Status**: https://status.tpt-transport.com
- **Developer Forum**: https://forum.tpt-transport.com
- **Email Support**: api-support@tpt-transport.com

## Terms of Service

By using the TPT Transport API, you agree to our [Terms of Service](https://tpt-transport.com/terms) and [Privacy Policy](https://tpt-transport.com/privacy).
