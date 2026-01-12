# Ascio Domain Names Provider

This provider integrates with the [Ascio Web Services API v3](https://aws.ascio.info/) to provide comprehensive domain name management functionality through the Upmind provisioning system.

## Overview

The Ascio provider supports all standard domain operations including registration, transfer, renewal, and management through Ascio's SOAP API v3. It handles both sandbox (OTE) and live environments with full error handling and data transformation.

## Features

- ✅ **Domain Availability Checking** - Multi-TLD availability verification
- ✅ **Domain Registration** - Complete registration with all contact types
- ✅ **Domain Transfers** - EPP code validation and transfer initiation
- ✅ **Domain Renewals** - Flexible renewal periods
- ✅ **Domain Information** - Complete domain data retrieval
- ✅ **Contact Management** - Registrant contact updates
- ✅ **Nameserver Management** - DNS server configuration
- ✅ **Domain Locking** - Transfer lock management
- ✅ **EPP Code Retrieval** - Auth code extraction
- ✅ **Queue Polling** - Order status and notification handling
- ✅ **Status Monitoring** - Normalized domain status reporting

## Requirements

### Ascio Account
- Valid Ascio reseller account with API access
- Sandbox (OTE) account for testing: [Request Demo Access](https://aws.ascio.info/)
- Live account credentials for production use

### Configuration Parameters

| Parameter | Required | Type | Description |
|-----------|----------|------|-------------|
| `account` | ✅ | string | Ascio account username/login |
| `password` | ✅ | string | Ascio account password |
| `sandbox` | ❌ | boolean | Use sandbox environment (default: false) |

### Environment Variables (Optional)

For Laravel applications, you can use environment variables:

```env
# Ascio Configuration
ASCIO_ACCOUNT=your-account-name
ASCIO_PASSWORD=your-account-password
ASCIO_SANDBOX=true  # Set to false for production
```

### PHP Requirements
- **PHP 8.1+** with SOAP extension enabled
- **Laravel 8.x+** (for service provider auto-discovery)
- **SOAP Extension** - Required for Ascio API communication
- **cURL Extension** - Required for HTTP(S) communication

```bash
# Check PHP extensions
php -m | grep -E "(soap|curl)"
```

## Installation

### 1. Provider Registration

The provider is automatically registered via Laravel's service provider discovery. Manually register if needed:

```php
// config/app.php
'providers' => [
    // ...
    Upmind\ProvisionProviders\DomainNames\LaravelServiceProvider::class,
],
```

### 2. Configuration

```php
use Upmind\ProvisionProviders\DomainNames\Ascio\Data\Configuration;

$configuration = new Configuration([
    'account' => 'your-ascio-account',
    'password' => 'your-ascio-password',
    'sandbox' => true, // Use false for production
]);
```

### 3. Provider Instantiation

```php
use Upmind\ProvisionProviders\DomainNames\Ascio\Provider;

$provider = new Provider($configuration);
```

## Usage Examples

### Domain Availability Check
```php
use Upmind\ProvisionProviders\DomainNames\Data\DacParams;

$params = DacParams::create([
    'sld' => 'example',
    'tlds' => ['com', 'net', 'org'],
]);

$result = $provider->domainAvailabilityCheck($params);

foreach ($result->domains as $domain) {
    echo "{$domain->domain}: " . ($domain->can_register ? 'Available' : 'Unavailable') . "\n";
}
```

### Domain Registration
```php
use Upmind\ProvisionProviders\DomainNames\Data\RegisterDomainParams;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\RegisterContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\NameserversParams;
use Upmind\ProvisionProviders\DomainNames\Data\Nameserver;

$contact = ContactParams::create([
    'name' => 'John Doe',
    'organisation' => 'Example Corp',
    'email' => 'john@example.com',
    'phone' => '+1.2125551234',
    'address1' => '123 Main Street',
    'city' => 'New York',
    'state' => 'NY',
    'postcode' => '10001',
    'country_code' => 'US',
]);

$params = RegisterDomainParams::create([
    'sld' => 'example',
    'tld' => 'com',
    'renew_years' => 2,
    'registrant' => RegisterContactParams::create(['register' => $contact]),
    'admin' => RegisterContactParams::create(['register' => $contact]),
    'tech' => RegisterContactParams::create(['register' => $contact]),
    'billing' => RegisterContactParams::create(['register' => $contact]),
    'nameservers' => NameserversParams::create([
        'ns' => [
            Nameserver::create(['host' => 'ns1.example.com']),
            Nameserver::create(['host' => 'ns2.example.com']),
        ]
    ]),
]);

$result = $provider->register($params);
echo "Registration Status: {$result->message}\n";
```

## API Endpoints

### Sandbox Environment
- **WSDL URL**: `https://aws.demo.ascio.com/v3/aws.wsdl`
- **Environment**: Testing and development
- **IP Whitelisting**: Required (configure in demo portal)

### Live Environment
- **WSDL URL**: `https://aws.ascio.com/v3/aws.wsdl`
- **Environment**: Production
- **IP Whitelisting**: Required (configure in partner portal)

## Authentication

The provider uses SOAP security headers for authentication:

```xml
<soap:Header>
    <SecurityHeaderDetails xmlns="http://www.ascio.com/2013/02">
        <Account>your-account</Account>
        <Password>your-password</Password>
    </SecurityHeaderDetails>
</soap:Header>
```

## Error Handling

The provider handles various error scenarios:

### API Errors
- **Authentication Failures** - Invalid credentials
- **Authorization Errors** - Insufficient permissions
- **Validation Errors** - Invalid parameters or data
- **Network Errors** - Connection timeouts or failures

### Error Messages
All errors are converted to `ProvisionFunctionError` with user-friendly messages:

```php
try {
    $result = $provider->register($params);
} catch (ProvisionFunctionError $e) {
    echo "Error: {$e->getMessage()}\n";
    // Handle error appropriately
}
```

## Testing

### Unit Tests
Comprehensive test suite covering all functionality:

```bash
# Run all Ascio tests
vendor/bin/phpunit tests/Unit/Ascio/

# Run specific test classes
vendor/bin/phpunit tests/Unit/Ascio/Helper/AscioApiTest.php
vendor/bin/phpunit tests/Unit/Ascio/ProviderTest.php
```

### Test Structure
- **`AscioApiTest`** - SOAP API integration tests
- **`ProviderTest`** - Provider method integration tests  
- **`ConfigurationTest`** - Configuration validation tests
- **`AscioIntegrationTest`** - Edge cases and real-world scenarios

### Test Configuration
Tests use mocked SOAP responses and don't require real API access:

```php
// Test configuration
$config = new Configuration([
    'account' => 'test-account',
    'password' => 'test-password', 
    'sandbox' => true,
]);
```

### Coverage
- **90%+ code coverage** across all classes
- **Error scenario testing** for robustness
- **Edge case validation** for international characters
- **Real-world scenario simulation** with complete data flows

## Limitations

### Unsupported Operations
- **Auto-renewal management** - Handled by Ascio's system
- **Glue record management** - Can be added if required
- **IPS tag operations** - UK-specific functionality
- **Domain verification status** - Provider-specific features

### Known Considerations
- **Order-based operations** - All changes go through Ascio's order system
- **Asynchronous processing** - Some operations complete asynchronously
- **Rate limiting** - Ascio may enforce API call limits
- **Contact validation** - Some TLDs have specific contact requirements

## Support

### Documentation
- [Ascio API Documentation](https://aws.ascio.info/api-v3/php5/domains-introduction.html)
- [Partner Portal](https://portal.ascio.com/) (Live)
- [Demo Portal](https://aws.demo.ascio.com/) (Sandbox)

### Troubleshooting

#### SOAP Connection Issues
```bash
# Verify SOAP extension
php -m | grep soap

# Test WSDL accessibility
curl -I https://aws.demo.ascio.com/v3/aws.wsdl
```

#### Authentication Issues
1. Verify credentials in appropriate portal (demo/live)
2. Check IP whitelisting configuration
3. Ensure account has API access permissions

#### Domain Operation Failures
1. Check domain status and eligibility
2. Verify contact data completeness and format
3. Ensure TLD-specific requirements are met
4. Check account balance and credit limits

## Development

### File Structure
```
src/Ascio/
├── README.md                    # This documentation
├── Data/
│   └── Configuration.php        # Configuration data class
├── Helper/
│   └── AscioApi.php            # SOAP API client helper
└── Provider.php                # Main provider implementation
```

### Key Classes

#### Configuration
Handles provider configuration with validation:
- Account credentials
- Environment selection (sandbox/live)
- Parameter validation rules

#### AscioApi
SOAP client wrapper providing:
- Authentication header management
- Request/response handling
- Error translation and handling
- Data format transformation

#### Provider
Main provider class implementing:
- Domain operations interface
- Business logic coordination
- Error handling and logging
- Result data transformation

## License

This provider is part of the Upmind Domain Names provision provider package and follows the same licensing terms.