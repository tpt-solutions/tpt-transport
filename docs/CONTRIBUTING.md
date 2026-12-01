# Contributing to TPT Transport

Thank you for your interest in contributing to TPT Transport! We welcome contributions from developers of all skill levels. This document provides guidelines and information for contributors.

## Table of Contents

1. [Code of Conduct](#code-of-conduct)
2. [Getting Started](#getting-started)
3. [Development Workflow](#development-workflow)
4. [Contributing Guidelines](#contributing-guidelines)
5. [Code Standards](#code-standards)
6. [Testing](#testing)
7. [Documentation](#documentation)
8. [Security](#security)
9. [Community](#community)

## Code of Conduct

### Our Pledge

We as members, contributors, and leaders pledge to make participation in our community a harassment-free experience for everyone, regardless of age, body size, visible or invisible disability, ethnicity, sex characteristics, gender identity and expression, level of experience, education, socio-economic status, nationality, personal appearance, race, caste, color, religion, or sexual identity and orientation.

### Our Standards

**Examples of behavior that contributes to a positive environment:**

- Using welcoming and inclusive language
- Being respectful of differing viewpoints and experiences
- Gracefully accepting constructive criticism
- Focusing on what is best for the community
- Showing empathy towards other community members

**Examples of unacceptable behavior:**

- The use of sexualized language or imagery
- Trolling, insulting/derogatory comments, and personal attacks
- Public or private harassment
- Publishing others' private information without permission
- Other conduct which could reasonably be considered inappropriate

### Enforcement

Instances of abusive, harassing, or otherwise unacceptable behavior may be reported by contacting the project team at conduct@tpt-transport.com. All complaints will be reviewed and investigated promptly and fairly.

## Getting Started

### Prerequisites

Before you begin, ensure you have:

- **Git** (2.25+)
- **PHP** (8.4+)
- **Composer** (2.0+)
- **Node.js** (18+)
- **PostgreSQL** (13+)
- **Redis** (6+)
- **Docker** (optional, for containerized development)

### Setting Up Development Environment

1. **Fork the repository:**
   ```bash
   # Fork on GitHub, then clone your fork
   git clone https://github.com/YOUR_USERNAME/tpt-transport.git
   cd tpt-transport
   ```

2. **Set up upstream remote:**
   ```bash
   git remote add upstream https://github.com/tpt-transport/tpt-transport.git
   git fetch upstream
   ```

3. **Install dependencies:**
   ```bash
   # Backend
   cd backend
   composer install

   # Frontend
   cd ../frontend/passenger
   npm install
   ```

4. **Set up environment:**
   ```bash
   # Copy configuration files
   cp backend/config/config.example.php backend/config/config.php
   cp frontend/passenger/.env.example frontend/passenger/.env

   # Set up database
   createdb tpt_transport_dev
   php backend/setup.php
   ```

5. **Start development servers:**
   ```bash
   # Backend (Terminal 1)
   cd backend
   php -S localhost:8000

   # Frontend (Terminal 2)
   cd frontend/passenger
   npm start
   ```

## Development Workflow

### 1. Choose an Issue

- Check the [GitHub Issues](https://github.com/tpt-transport/tpt-transport/issues) page
- Look for issues labeled `good first issue` or `help wanted`
- Comment on the issue to indicate you're working on it

### 2. Create a Branch

```bash
# Create and switch to a new branch
git checkout -b feature/your-feature-name
# or
git checkout -b fix/issue-number-description
```

### 3. Make Changes

- Write clear, focused commits
- Test your changes thoroughly
- Follow the coding standards
- Update documentation if needed

### 4. Test Your Changes

```bash
# Run backend tests
cd backend
composer test

# Run frontend tests
cd ../frontend/passenger
npm test

# Run integration tests
cd ../../tests
phpunit
```

### 5. Submit a Pull Request

```bash
# Push your branch
git push origin feature/your-feature-name

# Create a Pull Request on GitHub
```

## Contributing Guidelines

### Types of Contributions

#### Code Contributions
- **Bug fixes**: Fix existing issues
- **Features**: Implement new functionality
- **Refactoring**: Improve code structure
- **Performance**: Optimize existing code
- **Security**: Address security vulnerabilities

#### Non-Code Contributions
- **Documentation**: Improve docs, write tutorials
- **Testing**: Add test cases, improve coverage
- **Design**: UI/UX improvements
- **Translation**: Add new languages
- **Community**: Help other contributors

### Pull Request Guidelines

#### Before Submitting
- [ ] Tests pass locally
- [ ] Code follows style guidelines
- [ ] Documentation is updated
- [ ] Commit messages are clear
- [ ] Branch is up to date with main

#### PR Template
```markdown
## Description
Brief description of the changes made.

## Type of Change
- [ ] Bug fix
- [ ] New feature
- [ ] Breaking change
- [ ] Documentation update

## Testing
- [ ] Unit tests added/updated
- [ ] Integration tests added/updated
- [ ] Manual testing completed

## Checklist
- [ ] Code follows project standards
- [ ] Documentation updated
- [ ] Tests pass
- [ ] No breaking changes
```

#### PR Review Process
1. Automated checks (CI/CD) must pass
2. At least one maintainer review required
3. All feedback addressed
4. Approved and merged by maintainer

## Code Standards

### PHP Standards

#### PSR Compliance
- Follow PSR-1 (Basic Coding Standard)
- Follow PSR-4 (Autoloading Standard)
- Follow PSR-12 (Extended Coding Style)

#### Code Style
```php
<?php

declare(strict_types=1);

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
            $user = User::findOrFail($userId);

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

#### Naming Conventions
- **Classes**: PascalCase (UserController, PaymentService)
- **Methods**: camelCase (getUserProfile, processPayment)
- **Variables**: camelCase ($userId, $paymentAmount)
- **Constants**: UPPER_SNAKE_CASE (MAX_RETRY_ATTEMPTS)
- **Files**: PascalCase matching class name

### JavaScript Standards

#### ES6+ Features
```javascript
// Use arrow functions
const getUser = async (userId) => {
  try {
    const response = await fetch(`/api/users/${userId}`);
    const user = await response.json();
    return user;
  } catch (error) {
    console.error('Failed to fetch user:', error);
    throw error;
  }
};

// Use destructuring
const { id, name, email } = user;

// Use template literals
const greeting = `Hello, ${name}!`;
```

#### React Best Practices
```javascript
// Use functional components with hooks
import React, { useState, useEffect } from 'react';

const UserProfile = ({ userId }) => {
  const [user, setUser] = useState(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    const fetchUser = async () => {
      try {
        const userData = await getUser(userId);
        setUser(userData);
      } catch (error) {
        console.error('Failed to fetch user:', error);
      } finally {
        setLoading(false);
      }
    };

    fetchUser();
  }, [userId]);

  if (loading) return <div>Loading...</div>;

  return (
    <div className="user-profile">
      <h2>{user.name}</h2>
      <p>{user.email}</p>
    </div>
  );
};

export default UserProfile;
```

### Commit Message Standards

#### Format
```
type(scope): description

[optional body]

[optional footer]
```

#### Types
- **feat**: New feature
- **fix**: Bug fix
- **docs**: Documentation changes
- **style**: Code style changes
- **refactor**: Code refactoring
- **test**: Test additions/modifications
- **chore**: Maintenance tasks

#### Examples
```
feat(auth): add two-factor authentication

User can now enable 2FA for enhanced security.
Security codes are sent via SMS and email.

Closes #123
```

```
fix(payment): resolve stripe webhook signature validation

Fixed issue where webhook signatures were not being validated
correctly, causing payment status updates to fail.

Fixes #456
```

## Testing

### Testing Strategy

#### Unit Tests
- Test individual functions and methods
- Mock external dependencies
- Focus on business logic

#### Integration Tests
- Test API endpoints
- Test database interactions
- Test external service integrations

#### End-to-End Tests
- Test complete user workflows
- Test across different devices
- Test real user scenarios

### Writing Tests

#### PHP Unit Tests
```php
<?php

namespace Tests\Unit\Api\Controllers;

use Tests\TestCase;
use App\Api\Controllers\UserController;
use App\Models\User;

class UserControllerTest extends TestCase
{
    public function test_get_user_profile_success()
    {
        // Arrange
        $user = User::factory()->create();
        $this->actingAs($user);

        // Act
        $response = $this->getJson('/api/user/profile');

        // Assert
        $response->assertStatus(200)
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'user' => [
                            'id',
                            'email',
                            'first_name',
                            'last_name'
                        ]
                    ]
                ]);
    }

    public function test_get_user_profile_unauthorized()
    {
        // Act
        $response = $this->getJson('/api/user/profile');

        // Assert
        $response->assertStatus(401)
                ->assertJson([
                    'success' => false,
                    'error' => [
                        'code' => 'UNAUTHORIZED'
                    ]
                ]);
    }
}
```

#### JavaScript Unit Tests
```javascript
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import UserProfile from '../components/UserProfile';

describe('UserProfile', () => {
  const mockUser = {
    id: 1,
    name: 'John Doe',
    email: 'john@example.com'
  };

  beforeEach(() => {
    // Mock API call
    global.fetch = jest.fn(() =>
      Promise.resolve({
        json: () => Promise.resolve(mockUser)
      })
    );
  });

  afterEach(() => {
    jest.clearAllMocks();
  });

  test('renders user information', async () => {
    render(<UserProfile userId={1} />);

    await waitFor(() => {
      expect(screen.getByText('John Doe')).toBeInTheDocument();
      expect(screen.getByText('john@example.com')).toBeInTheDocument();
    });
  });

  test('handles loading state', () => {
    render(<UserProfile userId={1} />);

    expect(screen.getByText('Loading...')).toBeInTheDocument();
  });

  test('handles error state', async () => {
    global.fetch.mockImplementationOnce(() =>
      Promise.reject(new Error('API Error'))
    );

    render(<UserProfile userId={1} />);

    await waitFor(() => {
      expect(screen.getByText('Error loading user')).toBeInTheDocument();
    });
  });
});
```

### Test Coverage

- **Backend**: Aim for 80%+ code coverage
- **Frontend**: Aim for 70%+ code coverage
- **Critical paths**: 90%+ coverage required

## Documentation

### Documentation Standards

#### README Files
Every component should have a README.md with:
- Purpose and scope
- Installation instructions
- Usage examples
- API reference
- Contributing guidelines

#### Code Documentation
```php
/**
 * Calculate trip fare based on distance and time
 *
 * @param float $distance Distance in kilometers
 * @param int $duration Duration in minutes
 * @param array $options Additional fare options
 * @return float Calculated fare amount
 * @throws InvalidArgumentException If distance or duration is invalid
 */
public function calculateFare(float $distance, int $duration, array $options = []): float
{
    if ($distance <= 0 || $duration <= 0) {
        throw new InvalidArgumentException('Distance and duration must be positive');
    }

    // Calculation logic here
}
```

#### API Documentation
```javascript
/**
 * Fetch user trips with pagination
 *
 * @param {Object} options - Query options
 * @param {number} options.limit - Number of trips to fetch (default: 20)
 * @param {number} options.offset - Pagination offset (default: 0)
 * @param {string} options.status - Filter by trip status
 * @returns {Promise<Object>} Paginated trip results
 *
 * @example
 * const trips = await getUserTrips({ limit: 10, status: 'completed' });
 * console.log(trips.data); // Array of trip objects
 */
async function getUserTrips(options = {}) {
  const params = new URLSearchParams({
    limit: options.limit || 20,
    offset: options.offset || 0,
    ...(options.status && { status: options.status })
  });

  const response = await fetch(`/api/trips?${params}`);
  return response.json();
}
```

## Security

### Security Guidelines

#### Input Validation
```php
// Always validate user input
$validated = $request->validate([
    'email' => 'required|email|max:255',
    'password' => 'required|min:8|max:255|regex:/[a-z]/|regex:/[A-Z]/|regex:/[0-9]/',
    'amount' => 'required|numeric|min:0|max:1000'
]);
```

#### SQL Injection Prevention
```php
// Use parameterized queries
$user = DB::select('SELECT * FROM users WHERE id = ? AND status = ?', [
    $userId,
    'active'
]);

// Or use Eloquent
$user = User::where('id', $userId)
    ->where('status', 'active')
    ->first();
```

#### XSS Prevention
```javascript
// Sanitize user input
import DOMPurify from 'dompurify';

const sanitizedContent = DOMPurify.sanitize(userInput);

// Use React's built-in protection
const element = <div dangerouslySetInnerHTML={{ __html: sanitizedContent }} />;
```

#### Authentication & Authorization
```php
// Check user permissions
if (!$user->can('manage_users')) {
    abort(403, 'Unauthorized');
}

// Use middleware for route protection
Route::middleware(['auth', 'can:manage_trips'])->group(function () {
    Route::get('/admin/trips', [AdminController::class, 'trips']);
});
```

### Reporting Security Issues

If you discover a security vulnerability:

1. **DO NOT** create a public GitHub issue
2. Email security@tpt-transport.com with details
3. Include steps to reproduce the vulnerability
4. Allow reasonable time for fix before public disclosure

## Community

### Communication Channels

- **GitHub Issues**: Bug reports and feature requests
- **GitHub Discussions**: General discussions and Q&A
- **Discord**: Real-time chat for contributors
- **Newsletter**: Monthly updates and announcements

### Getting Help

#### For Contributors
- Check existing issues and documentation first
- Use GitHub Discussions for questions
- Join our Discord community
- Attend virtual office hours (schedule in Discord)

#### For Maintainers
- Review pull requests promptly
- Provide constructive feedback
- Help contributors understand project direction
- Maintain code quality standards

### Recognition

We recognize contributions in several ways:

#### GitHub Recognition
- Contributors appear in repository insights
- Top contributors featured in release notes
- Special "Contributor" badge for active participants

#### Community Recognition
- Featured in monthly newsletter
- Highlighted in community showcase
- Invitation to contributor events

#### Professional Recognition
- LinkedIn endorsements
- Certificate of contribution
- Reference for future opportunities

### Events and Meetups

We host regular events for contributors:

- **Virtual Office Hours**: Weekly Q&A sessions
- **Hackathons**: Quarterly coding events
- **Contributor Meetups**: Monthly virtual meetups
- **Conference Talks**: Speaking opportunities

## License

TPT Transport is dual-licensed under the MIT License or the Apache License, Version 2.0, at your option (see [LICENSE](../LICENSE), [LICENSE-MIT](../LICENSE-MIT) and [LICENSE-APACHE](../LICENSE-APACHE)). By contributing to TPT Transport, you agree that your contributions will be dual-licensed under the same terms, without any additional terms or conditions.

## Acknowledgments

We would like to thank all contributors who have helped make TPT Transport better:

- Core team members
- Bug reporters
- Feature requesters
- Documentation writers
- Community supporters

---

Thank you for contributing to TPT Transport! Your efforts help make public transportation more accessible and efficient for everyone.

*Last updated: January 15, 2025*
