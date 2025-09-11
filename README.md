# 🚗 TPT Transport Platform

[![License: GPL v3](https://img.shields.io/badge/License-GPLv3-blue.svg)](https://www.gnu.org/licenses/gpl-3.0)
[![PHP Version](https://img.shields.io/badge/PHP-8.1+-blue.svg)](https://php.net/)
[![Node.js Version](https://img.shields.io/badge/Node.js-18+-green.svg)](https://nodejs.org/)
[![Docker](https://img.shields.io/badge/Docker-Ready-blue.svg)](https://docker.com/)

A comprehensive, open-source transportation platform that connects passengers with drivers through an intuitive, secure, and efficient system. Built with modern technologies and optimized for high performance and scalability.

## 🌟 Features

### 🚀 **Core Platform Features**
- **Real-time Ride Matching**: Advanced algorithms for optimal driver-passenger matching
- **Multi-modal Transport**: Support for rides, deliveries, and scheduled services
- **GPS Tracking**: Real-time location tracking with geofencing capabilities
- **Secure Payments**: Multiple payment gateways with fraud detection
- **Rating System**: Driver and passenger rating with quality assurance
- **Route Optimization**: AI-powered route planning and traffic optimization

### 📱 **Mobile Applications**
- **Passenger App**: iOS and Android apps with PWA support
- **Driver App**: Dedicated driver interface with earnings tracking
- **Admin Dashboard**: Comprehensive management and analytics platform

### 🔒 **Security & Compliance**
- **End-to-end Encryption**: All communications and data encrypted
- **GDPR Compliance**: Privacy-first design with data anonymization
- **Fraud Detection**: Advanced algorithms to prevent fraudulent activities
- **Audit Logging**: Complete audit trail for all transactions
- **Device Fingerprinting**: Enhanced security with device recognition

### 📊 **Analytics & Insights**
- **Real-time Analytics**: Live dashboard with key performance indicators
- **Revenue Tracking**: Detailed financial reporting and analytics
- **User Behavior Analysis**: Insights into user patterns and preferences
- **Performance Monitoring**: System health and performance metrics

### 🛠️ **Developer Experience**
- **RESTful API**: Well-documented API with OpenAPI specification
- **SDK Support**: PHP, JavaScript, and mobile SDKs
- **Webhook Integration**: Real-time event notifications
- **Plugin Architecture**: Extensible with custom plugins and modules

## 🏗️ Architecture

```
TPT Transport Platform
├── backend/                 # PHP API Backend
│   ├── src/Core/           # Core business logic
│   ├── src/Api/            # REST API controllers
│   ├── src/Models/         # Data models
│   └── config/             # Configuration files
├── frontend/               # Web Applications
│   ├── passenger/          # Passenger PWA
│   └── driver/             # Driver PWA
├── admin/                  # Admin Dashboard
├── database/               # Database schema & migrations
├── docs/                   # Documentation
├── scripts/                # Deployment & setup scripts
├── tests/                  # Test suites
└── tpt-transport-landing-page/  # WordPress Plugin
```

## 🚀 Quick Start

### Prerequisites
- **Docker & Docker Compose** (recommended)
- **PHP 8.1+** with extensions: pdo, pdo_pgsql, mbstring, gd, redis
- **PostgreSQL 13+** with PostGIS extension
- **Redis 6+** for caching
- **Node.js 18+** for frontend builds
- **Composer** for PHP dependencies

### Installation

#### Option 1: Docker (Recommended)
```bash
# Clone the repository
git clone https://github.com/PhillipC05/tpt-transport.git
cd tpt-transport

# Start all services
docker-compose up -d

# Run database migrations
docker-compose exec backend php setup.php

# Build frontend assets
docker-compose exec frontend npm run build
```

#### Option 2: Manual Installation
```bash
# Clone and setup backend
git clone https://github.com/PhillipC05/tpt-transport.git
cd tpt-transport/backend

# Install PHP dependencies
composer install

# Setup database
php setup.php

# Configure environment
cp config/config.php.example config/config.php
# Edit config.php with your database credentials

# Setup frontend
cd ../frontend/passenger
npm install
npm run build
```

### Configuration

Create a `.env` file in the backend directory:

```env
# Database Configuration
DB_HOST=localhost
DB_PORT=5432
DB_NAME=tpt_transport
DB_USER=your_db_user
DB_PASSWORD=your_db_password

# Redis Configuration
REDIS_HOST=localhost
REDIS_PORT=6379
REDIS_PASSWORD=

# JWT Configuration
JWT_SECRET=your_jwt_secret_key
JWT_EXPIRE=3600

# Payment Configuration
STRIPE_PUBLISHABLE_KEY=pk_test_...
STRIPE_SECRET_KEY=sk_test_...

# Email Configuration
SMTP_HOST=smtp.gmail.com
SMTP_PORT=587
SMTP_USER=your_email@gmail.com
SMTP_PASSWORD=your_app_password

# CDN Configuration (optional)
CDN_URL=https://cdn.tpt-transport.com
CDN_ENABLED=true
```

## 📖 Documentation

### 📚 **Available Documentation**
- **[API Documentation](docs/API_DOCUMENTATION.md)** - Complete API reference
- **[User Guide](docs/USER_GUIDE.md)** - Platform usage instructions
- **[Developer Guide](docs/DEVELOPER_GUIDE.md)** - Development setup and guidelines
- **[Deployment Guide](docs/DEPLOYMENT_GUIDE.md)** - Production deployment instructions
- **[Troubleshooting](docs/TROUBLESHOOTING_GUIDE.md)** - Common issues and solutions

### 🔗 **Quick Links**
- [Postman Collection](docs/POSTMAN_COLLECTION.json) - API testing collection
- [Error Codes](docs/ERROR_CODES.md) - Complete error code reference
- [JavaScript SDK Example](docs/JS_SDK_EXAMPLE.html) - SDK usage examples

## 🧪 Testing

### Running Tests
```bash
# Backend tests
cd backend
composer test

# Frontend tests
cd frontend/passenger
npm test

# E2E tests
cd tests/E2E
npm run test:e2e
```

### Test Coverage
- **Unit Tests**: Core business logic testing
- **Integration Tests**: API endpoint testing
- **E2E Tests**: Full user journey testing
- **Security Tests**: Penetration testing and vulnerability assessment
- **Load Tests**: Performance and scalability testing

## 🚀 Deployment

### Production Deployment
```bash
# Build production images
docker-compose -f docker-compose.prod.yml build

# Deploy to production
docker-compose -f docker-compose.prod.yml up -d

# Run database migrations
docker-compose -f docker-compose.prod.yml exec backend php setup.php

# Setup monitoring
docker-compose -f docker-compose.prod.yml exec backend php scripts/setup-monitoring.sh
```

### Environment Setup Scripts
- `scripts/setup-production.sh` - Production server setup
- `scripts/setup-cdn.sh` - CDN configuration
- `scripts/setup-monitoring.sh` - Monitoring and logging setup
- `scripts/setup-ssl.sh` - SSL certificate setup

## 🔧 API Usage

### Authentication
```bash
# Login
curl -X POST https://api.tpt-transport.com/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"user@example.com","password":"password"}'

# Response
{
  "success": true,
  "data": {
    "token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9...",
    "user": {
      "id": 1,
      "name": "John Doe",
      "email": "user@example.com"
    }
  }
}
```

### Create a Ride Request
```bash
curl -X POST https://api.tpt-transport.com/rides \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "pickup_location": {
      "lat": -36.8485,
      "lng": 174.7633,
      "address": "Auckland CBD"
    },
    "dropoff_location": {
      "lat": -36.8509,
      "lng": 174.7645,
      "address": "Auckland Airport"
    },
    "service_type": "standard"
  }'
```

## 🤝 Contributing

We welcome contributions! Please see our [Contributing Guide](CONTRIBUTING.md) for details.

### Development Workflow
1. Fork the repository
2. Create a feature branch: `git checkout -b feature/your-feature`
3. Make your changes and add tests
4. Run the test suite: `composer test && npm test`
5. Submit a pull request

### Code Standards
- **PHP**: PSR-12 coding standards
- **JavaScript**: ESLint with Airbnb config
- **CSS**: BEM methodology
- **Testing**: PHPUnit for PHP, Jest for JavaScript

## 📊 Performance Optimizations

### Database Optimizations
- Composite indexes for common query patterns
- Query result caching with Redis
- Connection pooling for high concurrency
- Spatial indexes for location-based queries

### Frontend Optimizations
- Code splitting with webpack
- Lazy loading for images and components
- Service worker for offline functionality
- CDN integration for static assets

### Backend Optimizations
- OPcache configuration for PHP
- JIT compilation for performance
- HTTP/2 and gzip compression
- Database query optimization

## 🔒 Security

### Security Features
- **Input Validation**: Comprehensive input sanitization
- **Authentication**: JWT-based authentication with refresh tokens
- **Authorization**: Role-based access control (RBAC)
- **Encryption**: End-to-end encryption for sensitive data
- **Rate Limiting**: DDoS protection and abuse prevention
- **Audit Logging**: Complete audit trail for compliance

### Security Best Practices
- Regular security audits and penetration testing
- Dependency vulnerability scanning
- Secure coding practices and code reviews
- Regular security updates and patches

## 📈 Monitoring & Analytics

### System Monitoring
- **Application Performance**: Response times and error rates
- **Database Performance**: Query performance and connection pooling
- **Server Resources**: CPU, memory, and disk usage
- **User Activity**: Real-time user behavior analytics

### Business Analytics
- **Revenue Tracking**: Payment processing and financial metrics
- **User Engagement**: App usage and feature adoption
- **Geographic Analysis**: Service area performance
- **Driver Performance**: Earnings, ratings, and efficiency metrics

## 🌍 Internationalization

### Supported Languages
- English (en)
- Spanish (es)
- French (fr)
- German (de)
- Chinese (zh)
- Arabic (ar)

### Translation Management
```php
// Add translation strings
__('Hello, World!', 'tpt-transport');

// Load language files
load_plugin_textdomain('tpt-transport', false, dirname(plugin_basename(__FILE__)) . '/languages/');
```

## 📞 Support

### Getting Help
- **Documentation**: Check our comprehensive docs
- **GitHub Issues**: Report bugs and request features
- **Community Forum**: Join discussions with other developers
- **Professional Support**: Enterprise support available

### Contact Information
- **Email**: admin@transport.tptsolutions.co.nz
- **Website**: https://tpt-transport.com
- **GitHub**: https://github.com/PhillipC05/tpt-transport

## 📄 License

This project is licensed under the GNU General Public License v3.0 - see the [LICENSE](LICENSE) file for details.

```
TPT Transport Platform
Copyright (C) 2025 TPT Solutions

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
GNU General Public License for more details.
```

## 🙏 Acknowledgments

### Core Contributors
- **TPT Solutions Team**: Platform architecture and development
- **Open Source Community**: Libraries, frameworks, and tools

### Technologies Used
- **Backend**: PHP 8.1+, PostgreSQL, Redis, Nginx
- **Frontend**: JavaScript ES6+, React, Webpack
- **Mobile**: React Native, PWA technologies
- **DevOps**: Docker, Kubernetes, CI/CD pipelines

### Special Thanks
- Transportation industry partners for domain expertise
- Beta testers and early adopters
- Security researchers and auditors

---

## 🎯 Roadmap

### Version 2.0 (Q1 2026)
- [ ] Multi-city support with region-specific features
- [ ] Advanced AI-powered matching algorithms
- [ ] Real-time traffic integration
- [ ] Enhanced mobile applications
- [ ] Advanced analytics dashboard

### Version 2.1 (Q2 2026)
- [ ] Electric vehicle integration
- [ ] Carbon footprint tracking
- [ ] Advanced payment options
- [ ] Third-party integrations
- [ ] Enhanced security features

---

**Built with ❤️ by TPT Solutions**

*Revolutionizing urban transportation, one ride at a time.* 🚗✨
