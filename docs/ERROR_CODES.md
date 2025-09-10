# TPT Transport API Error Codes

This document provides detailed information about error codes returned by the TPT Transport API.

## Error Response Format

All API errors follow this consistent format:

```json
{
  "success": false,
  "error": {
    "code": "ERROR_CODE",
    "message": "Human-readable error message",
    "details": {
      "field_name": ["Specific field error"],
      "another_field": ["Another specific error"]
    }
  }
}
```

## Authentication Errors (4000-4099)

### 4001 - INVALID_CREDENTIALS
**HTTP Status:** 401
**Description:** The provided email/password combination is incorrect.

```json
{
  "success": false,
  "error": {
    "code": "INVALID_CREDENTIALS",
    "message": "Invalid email or password"
  }
}
```

### 4002 - TOKEN_EXPIRED
**HTTP Status:** 401
**Description:** The JWT token has expired and needs to be refreshed.

```json
{
  "success": false,
  "error": {
    "code": "TOKEN_EXPIRED",
    "message": "Token has expired",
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
  "success": false,
  "error": {
    "code": "INVALID_TOKEN",
    "message": "Invalid or malformed token"
  }
}
```

### 4004 - TOKEN_MISSING
**HTTP Status:** 401
**Description:** No authentication token was provided.

```json
{
  "success": false,
  "error": {
    "code": "TOKEN_MISSING",
    "message": "Authentication token required"
  }
}
```

## Authorization Errors (4100-4199)

### 4101 - INSUFFICIENT_PERMISSIONS
**HTTP Status:** 403
**Description:** User does not have the required permissions for this action.

```json
{
  "success": false,
  "error": {
    "code": "INSUFFICIENT_PERMISSIONS",
    "message": "You don't have permission to perform this action",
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
  "success": false,
  "error": {
    "code": "RESOURCE_ACCESS_DENIED",
    "message": "Access denied to this resource"
  }
}
```

### 4103 - ACCOUNT_SUSPENDED
**HTTP Status:** 403
**Description:** User account has been suspended.

```json
{
  "success": false,
  "error": {
    "code": "ACCOUNT_SUSPENDED",
    "message": "Your account has been suspended",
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
  "success": false,
  "error": {
    "code": "VALIDATION_ERROR",
    "message": "Invalid input data",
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
  "success": false,
  "error": {
    "code": "MISSING_REQUIRED_FIELD",
    "message": "Required field is missing",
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
  "success": false,
  "error": {
    "code": "INVALID_FORMAT",
    "message": "Invalid data format",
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
  "success": false,
  "error": {
    "code": "RESOURCE_NOT_FOUND",
    "message": "Resource not found",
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
  "success": false,
  "error": {
    "code": "RESOURCE_ALREADY_EXISTS",
    "message": "Resource already exists",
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
  "success": false,
  "error": {
    "code": "RESOURCE_CONFLICT",
    "message": "Operation conflicts with current state",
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
  "success": false,
  "error": {
    "code": "INSUFFICIENT_BALANCE",
    "message": "Insufficient balance",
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
  "success": false,
  "error": {
    "code": "PAYMENT_FAILED",
    "message": "Payment processing failed",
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
  "success": false,
  "error": {
    "code": "INVALID_PAYMENT_METHOD",
    "message": "Invalid payment method",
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
  "success": false,
  "error": {
    "code": "GIFT_EXPIRED",
    "message": "Gift code has expired",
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
  "success": false,
  "error": {
    "code": "GIFT_ALREADY_REDEEMED",
    "message": "Gift code has already been redeemed",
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
  "success": false,
  "error": {
    "code": "GROUP_NOT_FOUND",
    "message": "Group not found"
  }
}
```

### 4502 - GROUP_FULL
**HTTP Status:** 400
**Description:** Group has reached its maximum member limit.

```json
{
  "success": false,
  "error": {
    "code": "GROUP_FULL",
    "message": "Group has reached maximum member limit",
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
  "success": false,
  "error": {
    "code": "ALREADY_GROUP_MEMBER",
    "message": "User is already a member of this group"
  }
}
```

### 4504 - SPENDING_LIMIT_EXCEEDED
**HTTP Status:** 402
**Description:** Group member has exceeded their spending limit.

```json
{
  "success": false,
  "error": {
    "code": "SPENDING_LIMIT_EXCEEDED",
    "message": "Spending limit exceeded",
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
  "success": false,
  "error": {
    "code": "TRIP_ALREADY_COMPLETED",
    "message": "Trip has already been completed"
  }
}
```

### 4602 - INVALID_TRIP_STATUS
**HTTP Status:** 400
**Description:** Invalid status transition for trip.

```json
{
  "success": false,
  "error": {
    "code": "INVALID_TRIP_STATUS",
    "message": "Invalid trip status transition",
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
  "success": false,
  "error": {
    "code": "ROUTE_NOT_ACTIVE",
    "message": "Selected route is not currently active"
  }
}
```

## Rate Limiting Errors (4700-4799)

### 4701 - RATE_LIMIT_EXCEEDED
**HTTP Status:** 429
**Description:** Request rate limit has been exceeded.

```json
{
  "success": false,
  "error": {
    "code": "RATE_LIMIT_EXCEEDED",
    "message": "Too many requests. Please try again later."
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
  "success": false,
  "error": {
    "code": "INTERNAL_SERVER_ERROR",
    "message": "An unexpected error occurred",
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
  "success": false,
  "error": {
    "code": "DATABASE_ERROR",
    "message": "Database operation failed"
  }
}
```

### 5003 - EXTERNAL_SERVICE_ERROR
**HTTP Status:** 502
**Description:** External service (payment gateway, etc.) is unavailable.

```json
{
  "success": false,
  "error": {
    "code": "EXTERNAL_SERVICE_ERROR",
    "message": "External service temporarily unavailable",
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
  "success": false,
  "error": {
    "code": "MAINTENANCE_MODE",
    "message": "System is currently under maintenance",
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
