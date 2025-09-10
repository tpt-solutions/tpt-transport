# Contributing to TPT Transport

Thank you for your interest in contributing to TPT Transport! We welcome contributions from the community and are grateful for your help in making this project better.

## Table of Contents

- [Code of Conduct](#code-of-conduct)
- [Getting Started](#getting-started)
- [Development Setup](#development-setup)
- [How to Contribute](#how-to-contribute)
- [Development Workflow](#development-workflow)
- [Coding Standards](#coding-standards)
- [Testing](#testing)
- [Documentation](#documentation)
- [Security](#security)
- [Community](#community)

## Code of Conduct

This project follows a [Code of Conduct](CODE_OF_CONDUCT.md) to ensure a welcoming environment for all contributors. By participating, you agree to uphold this code.

## Getting Started

### Prerequisites

Before you begin, ensure you have the following installed:

- **PHP 8.3+** with required extensions
- **PostgreSQL 13+**
- **Redis 6+**
- **Node.js 16+** and npm
- **Composer** (PHP dependency manager)
- **Git**

### Quick Setup

1. **Fork the repository** on GitHub
2. **Clone your fork**:
   ```bash
   git clone https://github.com/your-username/tpt-transport.git
   cd tpt-transport
   ```

3. **Set up the development environment**:
   ```bash
   # Copy environment configuration
   cp backend/config/config.example.php backend/config/config.php

   # Install PHP dependencies
   cd backend
   composer install

   # Install frontend dependencies
   cd ../frontend/passenger
   npm install

   cd ../frontend/driver
   npm install

   cd ../admin
   npm install
   ```

4. **Set up the database**:
   ```bash
   # Create PostgreSQL database
   createdb tpt_transport_dev

   # Run migrations
   cd backend
   php scripts/migrate.php
   ```

5. **Start development servers**:
   ```bash
   # Backend API
   php -S localhost:8000 -t backend

   # Frontend apps (in separate terminals)
   cd frontend/passenger && npm run dev
   cd frontend/driver && npm run dev
   cd admin && npm run dev
   ```

## Development Setup

### Environment Configuration

Create a `backend/config/config.php` file based on the example:

```php
<?php
return [
    'database' => [
        'host' => 'localhost',
        'port' => 5432,
        'database' => 'tpt_transport_dev',
        'username' => 'your_db_user',
        'password' => 'your_db_password'
    ],
    'redis' => [
        'host' => 'localhost',
        'port' => 6379
    ],
    'jwt' => [
        'secret' => 'your-jwt-secret-key'
    ]
];
```

### IDE Setup

We recommend using:
- **VS Code** with PHP, JavaScript, and PostgreSQL extensions
- **PHPStorm** for advanced PHP development
- **Prettier** for code formatting

## How to Contribute

### Types of Contributions

We welcome various types of contributions:

- 🐛 **Bug fixes** - Fix existing issues
- 🚀 **Features** - Add new functionality
- 📚 **Documentation** - Improve docs or add examples
- 🧪 **Tests** - Add or improve test coverage
- 🎨 **UI/UX** - Improve user interface and experience
- 🔧 **Tools** - Development tools and scripts
- 🌐 **Internationalization** - Add language support

### Finding Issues to Work On

1. Check the [Issues](https://github.com/tpt-transport/tpt-transport/issues) page
2. Look for issues labeled `good first issue` or `help wanted`
3. Comment on the issue to indicate you're working on it
4. Wait for maintainer approval before starting work

### Reporting Bugs

When reporting bugs, please use the [Bug Report template](.github/ISSUE_TEMPLATE/bug_report.md) and include:

- Clear description of the issue
- Steps to reproduce
- Expected vs actual behavior
- Environment details
- Screenshots/logs if applicable

### Feature Requests

For feature requests, use the [Feature Request template](.github/ISSUE_TEMPLATE/feature_request.md) and include:

- Problem statement
- Proposed solution
- Alternative approaches considered
- Business value and user impact

## Development Workflow

### 1. Create a Branch

```bash
# Create and switch to a new branch
git checkout -b feature/your-feature-name
# or
git checkout -b bugfix/issue-number-description
```

### 2. Make Changes

- Write clear, focused commits
- Follow the coding standards
- Add tests for new functionality
- Update documentation as needed

### 3. Test Your Changes

```bash
# Run PHP tests
cd backend
./vendor/bin/phpunit

# Run JavaScript tests
cd frontend/passenger
npm test

# Run integration tests
cd backend
./vendor/bin/phpunit tests/Integration/
```

### 4. Commit Your Changes

```bash
# Stage your changes
git add .

# Commit with a clear message
git commit -m "feat: add user authentication feature

- Implement JWT token generation
- Add login/logout endpoints
- Update user model with auth fields
- Add authentication middleware

Closes #123"
```

### 5. Push and Create Pull Request

```bash
# Push your branch
git push origin feature/your-feature-name

# Create a Pull Request on GitHub
```

## Coding Standards

### PHP Standards

We follow PSR-12 coding standards:

```php
<?php
// Good example
namespace TPT\Api\Controllers;

use TPT\Core\Database;
use TPT\Core\Response;

class UserController
{
    private $db;
    private $response;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->response = new Response();
    }

    public function getUser(int $userId): array
    {
        // Implementation
    }
}
```

### JavaScript Standards

We use ESLint and Prettier for JavaScript:

```javascript
// Good example
class UserService {
  constructor(apiClient) {
    this.apiClient = apiClient;
  }

  async getUser(userId) {
    try {
      const response = await this.apiClient.get(`/users/${userId}`);
      return response.data;
    } catch (error) {
      console.error('Failed to fetch user:', error);
      throw error;
    }
  }
}
```

### Commit Message Format

We use conventional commits:

```
type(scope): description

[optional body]

[optional footer]
```

Types:
- `feat`: New feature
- `fix`: Bug fix
- `docs`: Documentation
- `style`: Code style changes
- `refactor`: Code refactoring
- `test`: Adding tests
- `chore`: Maintenance tasks

Examples:
```
feat(auth): add multi-factor authentication
fix(api): resolve user creation race condition
docs(readme): update installation instructions
```

## Testing

### Running Tests

```bash
# All tests
./run-tests.sh

# PHP unit tests
cd backend && ./vendor/bin/phpunit

# JavaScript tests
cd frontend/passenger && npm test

# Integration tests
cd backend && ./vendor/bin/phpunit tests/Integration/

# E2E tests
cd tests/E2E && npm test
```

### Writing Tests

#### PHP Tests

```php
<?php
use PHPUnit\Framework\TestCase;
use TPT\Api\Controllers\UserController;

class UserControllerTest extends TestCase
{
    public function testGetUserReturnsUserData()
    {
        // Arrange
        $controller = new UserController();
        $userId = 123;

        // Act
        $result = $controller->getUser($userId);

        // Assert
        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
        $this->assertEquals($userId, $result['id']);
    }
}
```

#### JavaScript Tests

```javascript
import { render, screen } from '@testing-library/react';
import UserProfile from './UserProfile';

test('displays user name', () => {
  const user = { name: 'John Doe', email: 'john@example.com' };
  render(<UserProfile user={user} />);

  expect(screen.getByText('John Doe')).toBeInTheDocument();
  expect(screen.getByText('john@example.com')).toBeInTheDocument();
});
```

### Test Coverage

Aim for high test coverage:

- **Unit tests**: 80%+ coverage
- **Integration tests**: Cover critical user journeys
- **E2E tests**: Cover complete user workflows

## Documentation

### API Documentation

When adding new API endpoints:

1. Add PHPDoc comments to controller methods
2. Update the API documentation in `docs/API_DOCUMENTATION.md`
3. Add examples to Postman collection

### Code Documentation

- Use PHPDoc for PHP classes and methods
- Use JSDoc for JavaScript functions
- Keep README files up to date
- Document breaking changes

### User Documentation

- Update user guides for new features
- Add screenshots for UI changes
- Create video tutorials for complex features

## Security

### Security Considerations

- Never commit sensitive data (API keys, passwords, etc.)
- Use environment variables for configuration
- Follow OWASP guidelines for web security
- Implement proper input validation and sanitization
- Use HTTPS in production

### Reporting Security Issues

For security vulnerabilities, please use the [Security Vulnerability Report template](.github/ISSUE_TEMPLATE/security_vulnerability.md) or contact security@tpt-transport.com directly.

## Community

### Getting Help

- 📧 **Email**: dev@tpt-transport.com
- 💬 **Discussions**: [GitHub Discussions](https://github.com/tpt-transport/tpt-transport/discussions)
- 🐛 **Issues**: [GitHub Issues](https://github.com/tpt-transport/tpt-transport/issues)
- 📖 **Documentation**: [docs/](docs/)

### Recognition

Contributors are recognized through:
- GitHub contributor statistics
- Mention in release notes
- Contributor spotlight in newsletters
- Invitation to contributor meetings

### Governance

The project is governed by:
- **Maintainers**: Core team responsible for project direction
- **Contributors**: Community members who contribute code
- **Users**: Community members who use and provide feedback

## License

By contributing to TPT Transport, you agree that your contributions will be licensed under the same license as the project (MIT License).

## Recognition

We appreciate all contributions, big and small! Every contribution helps make TPT Transport better for everyone.

Thank you for being part of our community! 🚀
