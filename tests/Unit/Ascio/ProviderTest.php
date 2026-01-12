<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\Ascio;

use Carbon\Carbon;
use SoapClient;
use SoapFault;
use Illuminate\Foundation\Testing\WithFaker;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\Ascio\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\Ascio\Helper\AscioApi;
use Upmind\ProvisionProviders\DomainNames\Ascio\Provider;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacParams;
use Upmind\ProvisionProviders\DomainNames\Data\DomainInfoParams;
use Upmind\ProvisionProviders\DomainNames\Data\EppParams;
use Upmind\ProvisionProviders\DomainNames\Data\LockParams;
use Upmind\ProvisionProviders\DomainNames\Data\Nameserver;
use Upmind\ProvisionProviders\DomainNames\Data\NameserversParams;
use Upmind\ProvisionProviders\DomainNames\Data\PollParams;
use Upmind\ProvisionProviders\DomainNames\Data\RegisterDomainParams;
use Upmind\ProvisionProviders\DomainNames\Data\RegisterContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\RenewParams;
use Upmind\ProvisionProviders\DomainNames\Data\TransferParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateDomainContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateNameserversParams;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;
use PHPUnit\Framework\MockObject\MockObject;

class ProviderTest extends TestCase
{
    use WithFaker;

    private Provider $provider;
    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = new Configuration([
            'account' => 'test-account',
            'password' => 'test-password',
            'sandbox' => true,
        ]);

        $this->provider = new Provider($this->configuration);
    }

    public function test_about_provider_returns_correct_information(): void
    {
        $about = Provider::aboutProvider();

        $this->assertEquals('Ascio', $about->getName());
        $this->assertStringContainsString('Register, transfer, renew and manage domain names with Ascio', $about->getDescription());
        $this->assertStringContainsString('ascio-logo', $about->getLogoUrl());
    }

    public function test_domain_availability_check_returns_availability_results(): void
    {
        $sld = 'test-domain';
        $tlds = ['com', 'net', 'org'];

        $params = DacParams::create([
            'sld' => $sld,
            'tlds' => $tlds,
        ]);

        // Mock the API
        $mockApi = $this->createMock(AscioApi::class);
        $mockApi->expects($this->once())
            ->method('checkDomainAvailability')
            ->with($this->callback(function ($domains) use ($sld) {
                return in_array($sld . '.com', $domains) 
                    && in_array($sld . '.net', $domains) 
                    && in_array($sld . '.org', $domains);
            }))
            ->willReturn([
                $this->createMockDacDomain($sld . '.com', true),
                $this->createMockDacDomain($sld . '.net', false),
                $this->createMockDacDomain($sld . '.org', true),
            ]);

        $this->injectMockApi($mockApi);

        $result = $this->provider->domainAvailabilityCheck($params);

        $this->assertCount(3, $result->domains);
        $this->assertEquals($sld . '.com', $result->domains[0]->domain);
        $this->assertTrue($result->domains[0]->can_register);
        $this->assertFalse($result->domains[1]->can_register);
    }

    public function test_register_domain_validates_required_contacts(): void
    {
        $params = RegisterDomainParams::create([
            'sld' => 'test',
            'tld' => 'com',
            'renew_years' => 1,
            'nameservers' => NameserversParams::create([
                'ns' => [
                    Nameserver::create(['host' => 'ns1.example.com']),
                    Nameserver::create(['host' => 'ns2.example.com']),
                ]
            ]),
            // Missing contacts
        ]);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Registrant contact data is required');

        $this->provider->register($params);
    }

    public function test_register_domain_with_valid_data_succeeds(): void
    {
        $contact = $this->createValidContactParams();
        
        $params = RegisterDomainParams::create([
            'sld' => 'register-test',
            'tld' => 'com',
            'renew_years' => 2,
            'nameservers' => NameserversParams::create([
                'ns' => [
                    Nameserver::create(['host' => 'ns1.example.com']),
                    Nameserver::create(['host' => 'ns2.example.com']),
                ]
            ]),
            'registrant' => RegisterContactParams::create(['register' => $contact]),
            'admin' => RegisterContactParams::create(['register' => $contact]),
            'tech' => RegisterContactParams::create(['register' => $contact]),
            'billing' => RegisterContactParams::create(['register' => $contact]),
        ]);

        $mockApi = $this->createMock(AscioApi::class);
        
        // Mock availability check
        $mockApi->expects($this->once())
            ->method('checkDomainAvailability')
            ->willReturn([$this->createMockDacDomain('register-test.com', true)]);

        // Mock registration
        $mockApi->expects($this->once())
            ->method('registerDomain')
            ->with('register-test.com', 2, $this->anything(), ['ns1.example.com', 'ns2.example.com'])
            ->willReturn(['OrderId' => 'REG123']);

        // Mock domain info retrieval
        $mockApi->expects($this->once())
            ->method('getDomainInfo')
            ->with('register-test.com')
            ->willReturn($this->createMockDomainInfo('register-test.com'));

        $this->injectMockApi($mockApi);

        $result = $this->provider->register($params);

        $this->assertEquals('register-test.com', $result->domain);
        $this->assertStringContainsString('registration initiated successfully', $result->message);
    }

    public function test_transfer_domain_requires_epp_code(): void
    {
        $contact = $this->createValidContactParams();
        
        $params = TransferParams::create([
            'sld' => 'transfer-test',
            'tld' => 'com',
            'registrant' => RegisterContactParams::create(['register' => $contact]),
            // Missing epp_code
        ]);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('EPP/Auth code is required for domain transfer');

        $this->provider->transfer($params);
    }

    public function test_transfer_domain_with_valid_data_succeeds(): void
    {
        $contact = $this->createValidContactParams();
        
        $params = TransferParams::create([
            'sld' => 'transfer-test',
            'tld' => 'com',
            'epp_code' => 'AUTH123CODE',
            'registrant' => RegisterContactParams::create(['register' => $contact]),
            'admin' => RegisterContactParams::create(['register' => $contact]),
            'tech' => RegisterContactParams::create(['register' => $contact]),
            'billing' => RegisterContactParams::create(['register' => $contact]),
        ]);

        $mockApi = $this->createMock(AscioApi::class);
        
        // Mock domain info check (domain not in account)
        $mockApi->expects($this->once())
            ->method('getDomainInfo')
            ->willThrowException(new ProvisionFunctionError('Domain not found'));

        // Mock transfer
        $mockApi->expects($this->once())
            ->method('transferDomain')
            ->with('transfer-test.com', 'AUTH123CODE', $this->anything())
            ->willReturn(['OrderId' => 'TRANS123']);

        $this->injectMockApi($mockApi);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Transfer for transfer-test.com domain successfully initiated!');

        $this->provider->transfer($params);
    }

    public function test_renew_domain_succeeds(): void
    {
        $params = RenewParams::create([
            'sld' => 'renew-test',
            'tld' => 'com',
            'renew_years' => 1,
        ]);

        $mockApi = $this->createMock(AscioApi::class);
        
        $mockApi->expects($this->once())
            ->method('renewDomain')
            ->with('renew-test.com', 1)
            ->willReturn(['OrderId' => 'RENEW123']);

        $mockApi->expects($this->once())
            ->method('getDomainInfo')
            ->willReturn($this->createMockDomainInfo('renew-test.com'));

        $this->injectMockApi($mockApi);

        $result = $this->provider->renew($params);

        $this->assertEquals('renew-test.com', $result->domain);
        $this->assertStringContainsString('Renewal for renew-test.com domain was successful', $result->message);
    }

    public function test_get_domain_info_returns_domain_data(): void
    {
        $params = DomainInfoParams::create([
            'sld' => 'info-test',
            'tld' => 'com',
        ]);

        $mockApi = $this->createMock(AscioApi::class);
        $mockApi->expects($this->once())
            ->method('getDomainInfo')
            ->with('info-test.com')
            ->willReturn($this->createMockDomainInfo('info-test.com'));

        $this->injectMockApi($mockApi);

        $result = $this->provider->getInfo($params);

        $this->assertEquals('info-test.com', $result->domain);
        $this->assertEquals('Domain data obtained', $result->message);
    }

    public function test_update_registrant_contact_succeeds(): void
    {
        $contact = $this->createValidContactParams();
        
        $params = UpdateDomainContactParams::create([
            'sld' => 'update-test',
            'tld' => 'com',
            'contact' => $contact,
        ]);

        $mockApi = $this->createMock(AscioApi::class);
        $mockApi->expects($this->once())
            ->method('updateRegistrantContact')
            ->with('update-test.com', $contact)
            ->willReturn($this->createMockContactData());

        $this->injectMockApi($mockApi);

        $result = $this->provider->updateRegistrantContact($params);

        $this->assertEquals('John Doe', $result->name);
        $this->assertEquals('john@example.com', $result->email);
    }

    public function test_update_nameservers_succeeds(): void
    {
        $params = UpdateNameserversParams::create([
            'sld' => 'ns-test',
            'tld' => 'com',
            'ns' => [
                Nameserver::create(['host' => 'ns1.new.com']),
                Nameserver::create(['host' => 'ns2.new.com']),
            ],
        ]);

        $mockApi = $this->createMock(AscioApi::class);
        
        $mockResult = $this->createMock(\Upmind\ProvisionProviders\DomainNames\Data\NameserversResult::class);
        $mockResult->expects($this->once())
            ->method('setMessage')
            ->willReturnSelf();

        $mockApi->expects($this->once())
            ->method('updateNameservers')
            ->with('ns-test.com', ['ns1.new.com', 'ns2.new.com'])
            ->willReturn($mockResult);

        $this->injectMockApi($mockApi);

        $result = $this->provider->updateNameservers($params);

        $this->assertInstanceOf(\Upmind\ProvisionProviders\DomainNames\Data\NameserversResult::class, $result);
    }

    public function test_set_lock_enables_domain_lock(): void
    {
        $params = LockParams::create([
            'sld' => 'lock-test',
            'tld' => 'com',
            'lock' => true,
        ]);

        $mockApi = $this->createMock(AscioApi::class);
        
        $mockApi->expects($this->once())
            ->method('setDomainLock')
            ->with('lock-test.com', true);

        $mockApi->expects($this->once())
            ->method('getDomainInfo')
            ->willReturn($this->createMockDomainInfo('lock-test.com'));

        $this->injectMockApi($mockApi);

        $result = $this->provider->setLock($params);

        $this->assertEquals('lock-test.com', $result->domain);
        $this->assertStringContainsString('Domain lock enabled', $result->message);
    }

    public function test_set_lock_disables_domain_lock(): void
    {
        $params = LockParams::create([
            'sld' => 'unlock-test',
            'tld' => 'com',
            'lock' => false,
        ]);

        $mockApi = $this->createMock(AscioApi::class);
        
        $mockApi->expects($this->once())
            ->method('setDomainLock')
            ->with('unlock-test.com', false);

        $mockApi->expects($this->once())
            ->method('getDomainInfo')
            ->willReturn($this->createMockDomainInfo('unlock-test.com'));

        $this->injectMockApi($mockApi);

        $result = $this->provider->setLock($params);

        $this->assertStringContainsString('Domain lock disabled', $result->message);
    }

    public function test_get_epp_code_returns_auth_code(): void
    {
        $params = EppParams::create([
            'sld' => 'epp-test',
            'tld' => 'com',
        ]);

        $mockApi = $this->createMock(AscioApi::class);
        $mockApi->expects($this->once())
            ->method('getDomainAuthCode')
            ->with('epp-test.com')
            ->willReturn('AUTH123CODE456');

        $this->injectMockApi($mockApi);

        $result = $this->provider->getEppCode($params);

        $this->assertEquals('AUTH123CODE456', $result->epp_code);
        $this->assertEquals('EPP/Auth code obtained', $result->message);
    }

    public function test_get_epp_code_throws_error_when_empty(): void
    {
        $params = EppParams::create([
            'sld' => 'epp-test',
            'tld' => 'com',
        ]);

        $mockApi = $this->createMock(AscioApi::class);
        $mockApi->expects($this->once())
            ->method('getDomainAuthCode')
            ->willReturn('');

        $this->injectMockApi($mockApi);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Unable to obtain EPP code for this domain');

        $this->provider->getEppCode($params);
    }

    public function test_poll_returns_notifications(): void
    {
        $params = PollParams::create();

        $mockApi = $this->createMock(AscioApi::class);
        $mockApi->expects($this->once())
            ->method('pollQueue')
            ->willReturn([
                'MessageCount' => 2,
                'QueueItem' => [
                    'MessageId' => 'MSG123',
                    'Type' => 'DomainRegistered',
                    'Message' => 'Domain registration completed',
                    'ObjectName' => 'test.com',
                    'OrderId' => 'ORDER123',
                    'Status' => 'Completed',
                    'CreatedDate' => '2023-01-01T12:00:00Z',
                ],
            ]);

        $mockApi->expects($this->once())
            ->method('ackQueueMessage')
            ->with('MSG123');

        $this->injectMockApi($mockApi);

        $result = $this->provider->poll($params);

        $this->assertEquals(2, $result->count_remaining);
        $this->assertCount(1, $result->notifications);
        $this->assertEquals('MSG123', $result->notifications[0]['id']);
        $this->assertEquals('DomainRegistered', $result->notifications[0]['type']);
    }

    public function test_get_status_returns_domain_status(): void
    {
        $params = DomainInfoParams::create([
            'sld' => 'status-test',
            'tld' => 'com',
        ]);

        $mockApi = $this->createMock(AscioApi::class);
        $mockApi->expects($this->once())
            ->method('getDomainInfo')
            ->willReturn([
                'statuses' => ['ok'],
                'expires_at' => Carbon::now()->addYear(),
            ]);

        $this->injectMockApi($mockApi);

        $result = $this->provider->getStatus($params);

        $this->assertEquals('Active', $result->status);
        $this->assertInstanceOf(Carbon::class, $result->expires_at);
        $this->assertEquals(['ok'], $result->raw_statuses);
    }

    public function test_auto_renew_operations_not_supported(): void
    {
        $params = \Upmind\ProvisionProviders\DomainNames\Data\AutoRenewParams::create([
            'sld' => 'auto-renew-test',
            'tld' => 'com',
            'auto_renew' => true,
        ]);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Auto-renewal management is not supported for Ascio domains');

        $this->provider->setAutoRenew($params);
    }

    public function test_verification_operations_not_supported(): void
    {
        $verificationParams = \Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusParams::create([
            'sld' => 'verify-test',
            'tld' => 'com',
        ]);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Operation not supported');

        $this->provider->getVerificationStatus($verificationParams);
    }

    public function test_soap_connection_error_handling(): void
    {
        // Create provider with invalid configuration to trigger connection error
        $badConfig = new Configuration([
            'account' => 'invalid',
            'password' => 'invalid',
            'sandbox' => true,
        ]);

        $provider = new Provider($badConfig);

        // Use reflection to set a mock SOAP client that throws SoapFault
        $reflection = new \ReflectionClass($provider);
        $apiProperty = $reflection->getProperty('api');
        $apiProperty->setAccessible(true);
        
        // This would normally trigger a real SOAP connection
        $params = DacParams::create([
            'sld' => 'test',
            'tlds' => ['com'],
        ]);

        // Since we can't actually test SOAP connection failures without a real connection,
        // we'll test that the provider properly handles exceptions from the API layer
        $mockApi = $this->createMock(AscioApi::class);
        $mockApi->expects($this->once())
            ->method('checkDomainAvailability')
            ->willThrowException(new ProvisionFunctionError('SOAP connection failed'));

        $this->injectMockApi($mockApi);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('SOAP connection failed');

        $provider->domainAvailabilityCheck($params);
    }

    /**
     * Inject a mock API instance into the provider using reflection
     */
    private function injectMockApi(MockObject $mockApi): void
    {
        $reflection = new \ReflectionClass($this->provider);
        $apiProperty = $reflection->getProperty('api');
        $apiProperty->setAccessible(true);
        $apiProperty->setValue($this->provider, $mockApi);
    }

    private function createValidContactParams(): ContactParams
    {
        return ContactParams::create([
            'name' => 'John Doe',
            'organisation' => 'Test Company',
            'email' => 'john@example.com',
            'phone' => '+1.1234567890',
            'address1' => '123 Main St',
            'city' => 'New York',
            'state' => 'NY',
            'postcode' => '10001',
            'country_code' => 'US',
        ]);
    }

    private function createMockDacDomain(string $domain, bool $available): object
    {
        $mock = $this->createMock(\Upmind\ProvisionProviders\DomainNames\Data\DacDomain::class);
        $mock->domain = $domain;
        $mock->can_register = $available;
        $mock->can_transfer = !$available;
        $mock->is_premium = false;
        return $mock;
    }

    private function createMockDomainInfo(string $domain): array
    {
        return [
            'id' => 'DOMAIN123',
            'domain' => $domain,
            'statuses' => ['ok'],
            'locked' => false,
            'registrant' => $this->createMockContactData(),
            'ns' => [
                $this->createMockNameserver('ns1.example.com'),
                $this->createMockNameserver('ns2.example.com'),
            ],
            'created_at' => Carbon::now()->subYear(),
            'expires_at' => Carbon::now()->addYear(),
        ];
    }

    private function createMockContactData(): object
    {
        $mock = $this->createMock(\Upmind\ProvisionProviders\DomainNames\Data\ContactData::class);
        $mock->name = 'John Doe';
        $mock->email = 'john@example.com';
        $mock->phone = '+1.1234567890';
        $mock->organisation = 'Test Company';
        $mock->address1 = '123 Main St';
        $mock->city = 'New York';
        $mock->state = 'NY';
        $mock->postcode = '10001';
        $mock->country_code = 'US';
        return $mock;
    }

    private function createMockNameserver(string $host): object
    {
        $mock = $this->createMock(\Upmind\ProvisionProviders\DomainNames\Data\Nameserver::class);
        $mock->host = $host;
        return $mock;
    }
}