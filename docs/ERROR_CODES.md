# TPT Transport API Error Codes

This document provides detailed information about error codes returned by the TPT Transport API.

## Error Response Format

All API errors follow this consistent format:

```json
{
  "status": "error",
  "message": "Human-readable error message",
  "timestamp": "2026-12-01T10:00:00+00:00",
  "code": "ERROR_CODE",
  "errors": {
    "field_name": ["Specific field error"],
    "another_field": ["Another specific error"]
  }
}
```

`status` is always `"error"`. `message` is safe to show to users. `errors` appears on validation failures (HTTP 422). `code` appears where a specific code applies. The HTTP status code carries the category.

## Authentication Errors (4000-4099)

### 4001 - INVALID_CREDENTIALS
**HTTP Status:** 401
**Description:** The provided email/password combination is incorrect.

```json
{
  "status": "error",
  "message": "Invalid email or password",
  "code": "INVALID_CREDENTIALS"
  }
}
```

### 4002 - TOKEN_EXPIRED
**HTTP Status:** 401
**Description:** The JWT token has expired and needs to be refreshed.

```json
{
  "status": "error",
  "message": "Token has expired",
  "code": "TOKEN_EXPIRED",
    "details": {
      "expires_at": "2025-09-09T10:00:00Z"
    }
  }
}
```

### 4003 - INVALID_TOKEN
**HTTP Status:** 401
**Description:** The JWT token is malformed or invalid.

```json
{
  "status": "error",
  "message": "Invalid or malformed token",
  "code": "INVALID_TOKEN"
  }
}
```

### 4004 - TOKEN_MISSING
**HTTP Status:** 401
**Description:** No authentication token was provided.

```json
{
  "status": "error",
  "message": "Authentication token required",
  "code": "TOKEN_MISSING"
  }
}
```

## Authorization Errors (4100-4199)

### 4101 - INSUFFICIENT_PERMISSIONS
**HTTP Status:** 403
**Description:** User does not have the required permissions for this action.

```json
{
  "status": "error",
  "message": "You don't have permission to perform this action",
  "code": "INSUFFICIENT_PERMISSIONS",
    "details": {
      "required_permission": "users.manage",
      "user_permissions": ["users.view", "trips.create"]
    }
  }
}
```

### 4102 - RESOURCE_ACCESS_DENIED
**HTTP Status:** 403
**Description:** User cannot access the requested resource.

```json
{
  "status": "error",
  "message": "Access denied to this resource",
  "code": "RESOURCE_ACCESS_DENIED"
  }
}
```

### 4103 - ACCOUNT_SUSPENDED
**HTTP Status:** 403
**Description:** User account has been suspended.

```json
{
  "status": "error",
  "message": "Your account has been suspended",
  "code": "ACCOUNT_SUSPENDED",
    "details": {
      "suspended_at": "2025-09-09T10:00:00Z",
      "reason": "Violation of terms of service"
    }
  }
}
```

## Validation Errors (4200-4299)

### 4201 - VALIDATION_ERROR
**HTTP Status:** 400
**Description:** Input data failed validation.

```json
{
  "status": "error",
  "message": "Invalid input data",
  "code": "VALIDATION_ERROR",
    "details": {
      "email": ["Email is required", "Invalid email format"],
      "password": ["Password must be at least 8 characters"],
      "phone": ["Invalid phone number format"]
    }
  }
}
```

### 4202 - MISSING_REQUIRED_FIELD
**HTTP Status:** 400
**Description:** A required field is missing from the request.

```json
{
  "status": "error",
  "message": "Required field is missing",
  "code": "MISSING_REQUIRED_FIELD",
    "details": {
      "missing_fields": ["email", "password"]
    }
  }
}
```

### 4203 - INVALID_FORMAT
**HTTP Status:** 400
**Description:** Data format is invalid.

```json
{
  "status": "error",
  "message": "Invalid data format",
  "code": "INVALID_FORMAT",
    "details": {
      "field": "date_of_birth",
      "expected_format": "YYYY-MM-DD",
      "received": "09/09/2025"
    }
  }
}
```

## Resource Errors (4300-4399)

### 4301 - RESOURCE_NOT_FOUND
**HTTP Status:** 404
**Description:** The requested resource does not exist.

```json
{
  "status": "error",
  "message": "Resource not found",
  "code": "RESOURCE_NOT_FOUND",
    "details": {
      "resource_type": "user",
      "resource_id": "uuid-here"
    }
  }
}
```

### 4302 - RESOURCE_ALREADY_EXISTS
**HTTP Status:** 409
**Description:** A resource with the same unique identifier already exists.

```json
{
  "status": "error",
  "message": "Resource already exists",
  "code": "RESOURCE_ALREADY_EXISTS",
    "details": {
      "resource_type": "user",
      "field": "email",
      "value": "user@example.com"
    }
  }
}
```

### 4303 - RESOURCE_CONFLICT
**HTTP Status:** 409
**Description:** Operation conflicts with current resource state.

```json
{
  "status": "error",
  "message": "Operation conflicts with current state",
  "code": "RESOURCE_CONFLICT",
    "details": {
      "reason": "Trip is already completed",
      "current_status": "completed"
    }
  }
}
```

## Payment Errors (4400-4499)

### 4401 - INSUFFICIENT_BALANCE
**HTTP Status:** 402
**Description:** User has insufficient balance for the transaction.

```json
{
  "status": "error",
  "message": "Insufficient balance",
  "code": "INSUFFICIENT_BALANCE",
    "details": {
      "current_balance": 25.50,
      "required_amount": 50.00,
      "shortfall": 24.50
    }
  }
}
```

### 4402 - PAYMENT_FAILED
**HTTP Status:** 402
**Description:** Payment processing failed.

```json
{
  "status": "error",
  "message": "Payment processing failed",
  "code": "PAYMENT_FAILED",
    "details": {
      "payment_method": "credit_card",
      "reason": "Card declined",
      "gateway_error": "card_declined"
    }
  }
}
```

### 4403 - INVALID_PAYMENT_METHOD
**HTTP Status:** 400
**Description:** The specified payment method is not valid.

```json
{
  "status": "error",
  "message": "Invalid payment method",
  "code": "INVALID_PAYMENT_METHOD",
    "details": {
      "provided_method": "bitcoin",
      "supported_methods": ["credit_card", "paypal", "bank_transfer"]
    }
  }
}
```

### 4404 - GIFT_EXPIRED
**HTTP Status:** 400
**Description:** QR code gift has expired.

```json
{
  "status": "error",
  "message": "Gift code has expired",
  "code": "GIFT_EXPIRED",
    "details": {
      "expired_at": "2025-09-08T10:00:00Z",
      "code": "ABC123XYZ"
    }
  }
}
```

### 4405 - GIFT_ALREADY_REDEEMED
**HTTP Status:** 400
**Description:** QR code gift has already been redeemed.

```json
{
  "status": "error",
  "message": "Gift code has already been redeemed",
  "code": "GIFT_ALREADY_REDEEMED",
    "details": {
      "redeemed_at": "2025-09-09T09:30:00Z",
      "redeemed_by": "user@example.com"
    }
  }
}
```

## Group Errors (4500-4599)

### 4501 - GROUP_NOT_FOUND
**HTTP Status:** 404
**Description:** The specified group does not exist.

```json
{
  "status": "error",
  "message": "Group not found",
  "code": "GROUP_NOT_FOUND"
  }
}
```

### 4502 - GROUP_FULL
**HTTP Status:** 400
**Description:** Group has reached its maximum member limit.

```json
{
  "status": "error",
  "message": "Group has reached maximum member limit",
  "code": "GROUP_FULL",
    "details": {
      "current_members": 5,
      "max_members": 5
    }
  }
}
```

### 4503 - ALREADY_GROUP_MEMBER
**HTTP Status:** 400
**Description:** User is already a member of the group.

```json
{
  "status": "error",
  "message": "User is already a member of this group",
  "code": "ALREADY_GROUP_MEMBER"
  }
}
```

### 4504 - SPENDING_LIMIT_EXCEEDED
**HTTP Status:** 402
**Description:** Group member has exceeded their spending limit.

```json
{
  "status": "error",
  "message": "Spending limit exceeded",
  "code": "SPENDING_LIMIT_EXCEEDED",
    "details": {
      "spending_limit": 50.00,
      "current_spending": 45.00,
      "requested_amount": 10.00,
      "available_limit": 5.00
    }
  }
}
```

## Trip Errors (4600-4699)

### 4601 - TRIP_ALREADY_COMPLETED
**HTTP Status:** 400
**Description:** Attempting to modify a completed trip.

```json
{
  "status": "error",
  "message": "Trip has already been completed",
  "code": "TRIP_ALREADY_COMPLETED"
  }
}
```

### 4602 - INVALID_TRIP_STATUS
**HTTP Status:** 400
**Description:** Invalid status transition for trip.

```json
{
  "status": "error",
  "message": "Invalid trip status transition",
  "code": "INVALID_TRIP_STATUS",
    "details": {
      "current_status": "cancelled",
      "attempted_status": "completed",
      "valid_transitions": ["active", "suspended"]
    }
  }
}
```

### 4603 - ROUTE_NOT_ACTIVE
**HTTP Status:** 400
**Description:** The selected route is not currently active.

```json
{
  "status": "error",
  "message": "Selected route is not currently active",
  "code": "ROUTE_NOT_ACTIVE"
  }
}
```

## Rate Limiting Errors (4700-4799)

### 4701 - RATE_LIMIT_EXCEEDED
**HTTP Status:** 429
**Description:** Request rate limit has been exceeded.

```json
{
  "status": "error",
  "message": "Too many requests. Please try again later.",
  "code": "RATE_LIMIT_EXCEEDED"
  }
}
```

**Headers:**
```
X-RateLimit-Limit: 1000
X-RateLimit-Remaining: 0
X-RateLimit-Reset: 1638360000
Retry-After: 60
```

## System Errors (5000-5999)

### 5001 - INTERNAL_SERVER_ERROR
**HTTP Status:** 500
**Description:** An unexpected server error occurred.

```json
{
  "status": "error",
  "message": "An unexpected error occurred",
  "code": "INTERNAL_SERVER_ERROR",
    "details": {
      "request_id": "req_abc123xyz",
      "timestamp": "2025-09-09T10:00:00Z"
    }
  }
}
```

### 5002 - DATABASE_ERROR
**HTTP Status:** 500
**Description:** Database operation failed.

```json
{
  "status": "error",
  "message": "Database operation failed",
  "code": "DATABASE_ERROR"
  }
}
```

### 5003 - EXTERNAL_SERVICE_ERROR
**HTTP Status:** 502
**Description:** External service (payment gateway, etc.) is unavailable.

```json
{
  "status": "error",
  "message": "External service temporarily unavailable",
  "code": "EXTERNAL_SERVICE_ERROR",
    "details": {
      "service": "payment_gateway",
      "retry_after": 300
    }
  }
}
```

### 5004 - MAINTENANCE_MODE
**HTTP Status:** 503
**Description:** System is currently in maintenance mode.

```json
{
  "status": "error",
  "message": "System is currently under maintenance",
  "code": "MAINTENANCE_MODE",
    "details": {
      "estimated_completion": "2025-09-09T12:00:00Z",
      "contact_email": "support@tpt-transport.com"
    }
  }
}
```

## Handling Errors

### Client-Side Error Handling

```javascript
try {
  const response = await api.post('/trips', tripData);

  if (response.success) {
    // Handle success
    console.log('Trip created:', response.data.trip);
  } else {
    // Handle error
    const error = response.error;

    switch (error.code) {
      case 'VALIDATION_ERROR':
        // Show validation errors to user
        showValidationErrors(error.details);
        break;

      case 'INSUFFICIENT_BALANCE':
        // Prompt user to add funds
        promptAddFunds(error.details.shortfall);
        break;

      case 'RATE_LIMIT_EXCEEDED':
        // Show retry message
        showRetryMessage(error.message);
        break;

      default:
        // Show generic error
        showError(error.message);
    }
  }
} catch (networkError) {
  // Handle network errors
  showError('Network error. Please check your connection.');
}
```

### Error Recovery Strategies

1. **Retry Logic**: For temporary errors (502, 503, rate limits)
2. **User Feedback**: Clear error messages for user actions
3. **Fallback Options**: Alternative payment methods, routes, etc.
4. **Logging**: Client-side error logging for debugging

## Error Monitoring

All errors are automatically logged with the following information:
- Request ID for tracking
- User ID (if authenticated)
- IP address and user agent
- Timestamp and request details
- Stack trace (for server errors)

## Support

For help with specific errors:
- **Check Status Page**: https://status.tpt-transport.com
- **API Documentation**: https://docs.tpt-transport.com
- **Support Email**: api-support@tpt-transport.com
- **Community Forum**: https://community.tpt-transport.com

Include the following in support requests:
- Error code and message
- Request ID (from response headers)
- Steps to reproduce
- Your application version
