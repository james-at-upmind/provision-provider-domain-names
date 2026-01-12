<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\Ascio\Helper;

use Carbon\Carbon;
use SoapClient;
use SoapFault;
use SoapHeader;
use stdClass;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\Ascio\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\Ascio\Helper\AscioApi;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacDomain;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;
use PHPUnit\Framework\MockObject\MockObject;

class AscioApiTest extends TestCase
{
    private AscioApi $api;
    private MockObject|SoapClient $mockClient;
    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = new Configuration([
            'account' => 'test-account',
            'password' => 'test-password',
            'sandbox' => true,
        ]);

        $this->mockClient = $this->createMock(SoapClient::class);
        $this->api = new AscioApi($this->mockClient, $this->configuration);
    }

    public function test_get_wsdl_url_returns_sandbox_url_when_sandbox_is_true(): void
    {
        $sandboxConfig = new Configuration([
            'account' => 'test-account',
            'password' => 'test-password',
            'sandbox' => true,
        ]);

        $api = new AscioApi($this->mockClient, $sandboxConfig);
        
        $this->assertEquals('https://aws.demo.ascio.com/v3/aws.wsdl', $api->getWsdlUrl());
    }

    public function test_get_wsdl_url_returns_live_url_when_sandbox_is_false(): void
    {
        $liveConfig = new Configuration([
            'account' => 'test-account',
            'password' => 'test-password',
            'sandbox' => false,
        ]);

        $api = new AscioApi($this->mockClient, $liveConfig);
        
        $this->assertEquals('https://aws.ascio.com/v3/aws.wsdl', $api->getWsdlUrl());
    }

    public function test_check_domain_availability_returns_available_domains(): void
    {
        $domains = ['example.com', 'test.net'];
        
        $mockResponse = new stdClass();
        $mockResponse->AvailabilityInfoResult = [
            'ResultCode' => 200,
            'Available' => true,
            'Message' => 'Domain available',
            'IsPremium' => false,
        ];

        $this->mockClient->expects($this->exactly(2))
            ->method('__setSoapHeaders')
            ->with($this->isInstanceOf(SoapHeader::class));

        $this->mockClient->expects($this->exactly(2))
            ->method('__soapCall')
            ->with('AvailabilityInfo', $this->anything())
            ->willReturn($mockResponse);

        $result = $this->api->checkDomainAvailability($domains);

        $this->assertCount(2, $result);
        $this->assertInstanceOf(DacDomain::class, $result[0]);
        $this->assertEquals('example.com', $result[0]->domain);
        $this->assertTrue($result[0]->can_register);
        $this->assertFalse($result[0]->can_transfer);
        $this->assertFalse($result[0]->is_premium);
    }

    public function test_check_domain_availability_handles_unavailable_domains(): void
    {
        $domains = ['unavailable.com'];
        
        $mockResponse = new stdClass();
        $mockResponse->AvailabilityInfoResult = [
            'ResultCode' => 200,
            'Available' => false,
            'Message' => 'Domain unavailable',
            'IsPremium' => false,
        ];

        $this->mockClient->expects($this->once())
            ->method('__setSoapHeaders')
            ->with($this->isInstanceOf(SoapHeader::class));

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->willReturn($mockResponse);

        $result = $this->api->checkDomainAvailability($domains);

        $this->assertCount(1, $result);
        $this->assertFalse($result[0]->can_register);
        $this->assertTrue($result[0]->can_transfer);
    }

    public function test_check_domain_availability_handles_api_errors_gracefully(): void
    {
        $domains = ['error.com'];
        
        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->willThrowException(new SoapFault('Server', 'API Error'));

        $result = $this->api->checkDomainAvailability($domains);

        $this->assertCount(1, $result);
        $this->assertFalse($result[0]->can_register);
        $this->assertStringContainsString('Availability check failed', $result[0]->description);
    }

    public function test_register_domain_creates_proper_order_request(): void
    {
        $domainName = 'example.com';
        $period = 2;
        
        $contacts = [
            AscioApi::CONTACT_TYPE_REGISTRANT => $this->createContactParams(),
            AscioApi::CONTACT_TYPE_ADMIN => $this->createContactParams(),
            AscioApi::CONTACT_TYPE_TECH => $this->createContactParams(),
            AscioApi::CONTACT_TYPE_BILLING => $this->createContactParams(),
        ];
        
        $nameservers = ['ns1.example.com', 'ns2.example.com'];

        $mockResponse = new stdClass();
        $mockResponse->CreateOrderResult = [
            'ResultCode' => 200,
            'OrderId' => 'TEST123',
        ];

        $expectedParams = $this->callback(function ($params) use ($domainName, $period) {
            $request = $params['request'];
            return $request['Type'] === AscioApi::ORDER_TYPE_REGISTER
                && $request['Period'] === $period
                && $request['Domain']['DomainName'] === $domainName
                && isset($request['Domain']['Registrant'])
                && isset($request['Domain']['NameServers']);
        });

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->with('CreateOrder', $expectedParams)
            ->willReturn($mockResponse);

        $result = $this->api->registerDomain($domainName, $period, $contacts, $nameservers);

        $this->assertEquals(200, $result['ResultCode']);
        $this->assertEquals('TEST123', $result['OrderId']);
    }

    public function test_transfer_domain_creates_proper_order_request(): void
    {
        $domainName = 'transfer.com';
        $authCode = 'AUTH123';
        
        $contacts = [
            AscioApi::CONTACT_TYPE_REGISTRANT => $this->createContactParams(),
            AscioApi::CONTACT_TYPE_ADMIN => $this->createContactParams(),
            AscioApi::CONTACT_TYPE_TECH => $this->createContactParams(),
            AscioApi::CONTACT_TYPE_BILLING => $this->createContactParams(),
        ];

        $mockResponse = new stdClass();
        $mockResponse->CreateOrderResult = [
            'ResultCode' => 200,
            'OrderId' => 'TRANSFER123',
        ];

        $expectedParams = $this->callback(function ($params) use ($domainName, $authCode) {
            $request = $params['request'];
            return $request['Type'] === AscioApi::ORDER_TYPE_TRANSFER
                && $request['Domain']['DomainName'] === $domainName
                && $request['Domain']['AuthCode'] === $authCode;
        });

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->with('CreateOrder', $expectedParams)
            ->willReturn($mockResponse);

        $result = $this->api->transferDomain($domainName, $authCode, $contacts);

        $this->assertEquals(200, $result['ResultCode']);
        $this->assertEquals('TRANSFER123', $result['OrderId']);
    }

    public function test_renew_domain_creates_proper_order_request(): void
    {
        $domainName = 'renew.com';
        $period = 1;

        $mockResponse = new stdClass();
        $mockResponse->CreateOrderResult = [
            'ResultCode' => 200,
            'OrderId' => 'RENEW123',
        ];

        $expectedParams = $this->callback(function ($params) use ($domainName, $period) {
            $request = $params['request'];
            return $request['Type'] === AscioApi::ORDER_TYPE_RENEW
                && $request['Period'] === $period
                && $request['Domain']['DomainName'] === $domainName;
        });

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->with('CreateOrder', $expectedParams)
            ->willReturn($mockResponse);

        $result = $this->api->renewDomain($domainName, $period);

        $this->assertEquals(200, $result['ResultCode']);
        $this->assertEquals('RENEW123', $result['OrderId']);
    }

    public function test_get_domain_info_returns_parsed_domain_data(): void
    {
        $domainName = 'info.com';

        $mockResponse = new stdClass();
        $mockResponse->GetDomainResult = [
            'ResultCode' => 200,
            'Domain' => [
                'DomainHandle' => 'HANDLE123',
                'DomainName' => $domainName,
                'Status' => ['clientTransferProhibited', 'ok'],
                'Registrant' => [
                    'Handle' => 'REG123',
                    'FirstName' => 'John',
                    'LastName' => 'Doe',
                    'Email' => 'john@example.com',
                    'Phone' => '+1.1234567890',
                    'Address1' => '123 Main St',
                    'City' => 'New York',
                    'State' => 'NY',
                    'PostalCode' => '10001',
                    'CountryCode' => 'US',
                ],
                'NameServers' => [
                    ['HostName' => 'ns1.example.com'],
                    ['HostName' => 'ns2.example.com'],
                ],
                'CreatedDate' => '2022-01-01T00:00:00Z',
                'ExpireDate' => '2024-01-01T00:00:00Z',
            ],
        ];

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->with('GetDomain', $this->anything())
            ->willReturn($mockResponse);

        $result = $this->api->getDomainInfo($domainName);

        $this->assertEquals('HANDLE123', $result['id']);
        $this->assertEquals($domainName, $result['domain']);
        $this->assertIsArray($result['statuses']);
        $this->assertTrue($result['locked']);
        $this->assertInstanceOf(Carbon::class, $result['created_at']);
        $this->assertInstanceOf(Carbon::class, $result['expires_at']);
    }

    public function test_get_domain_info_throws_exception_when_domain_not_found(): void
    {
        $domainName = 'notfound.com';

        $mockResponse = new stdClass();
        $mockResponse->GetDomainResult = [
            'ResultCode' => 200,
            // No Domain field
        ];

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->willReturn($mockResponse);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Domain not found');

        $this->api->getDomainInfo($domainName);
    }

    public function test_update_nameservers_creates_proper_order(): void
    {
        $domainName = 'update.com';
        $nameservers = ['ns1.new.com', 'ns2.new.com'];

        $mockResponse = new stdClass();
        $mockResponse->CreateOrderResult = [
            'ResultCode' => 200,
            'OrderId' => 'NS123',
        ];

        $expectedParams = $this->callback(function ($params) use ($domainName) {
            $request = $params['request'];
            return $request['Type'] === AscioApi::ORDER_TYPE_NAMESERVER_UPDATE
                && $request['Domain']['DomainName'] === $domainName
                && isset($request['Domain']['NameServers']);
        });

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->with('CreateOrder', $expectedParams)
            ->willReturn($mockResponse);

        $result = $this->api->updateNameservers($domainName, $nameservers);

        $this->assertCount(2, $result->ns);
        $this->assertEquals('ns1.new.com', $result->ns[0]->host);
        $this->assertEquals('ns2.new.com', $result->ns[1]->host);
    }

    public function test_set_domain_lock_creates_proper_lock_order(): void
    {
        $domainName = 'lock.com';

        $mockResponse = new stdClass();
        $mockResponse->CreateOrderResult = [
            'ResultCode' => 200,
            'OrderId' => 'LOCK123',
        ];

        $expectedParams = $this->callback(function ($params) use ($domainName) {
            $request = $params['request'];
            return $request['Type'] === AscioApi::ORDER_TYPE_CHANGE_LOCKS
                && $request['Domain']['DomainName'] === $domainName
                && in_array('clientTransferProhibited', $request['Domain']['Status']);
        });

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->with('CreateOrder', $expectedParams)
            ->willReturn($mockResponse);

        $this->api->setDomainLock($domainName, true);

        // Test unlock
        $expectedUnlockParams = $this->callback(function ($params) use ($domainName) {
            $request = $params['request'];
            return $request['Type'] === AscioApi::ORDER_TYPE_CHANGE_LOCKS
                && $request['Domain']['DomainName'] === $domainName
                && empty($request['Domain']['Status']);
        });

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->with('CreateOrder', $expectedUnlockParams)
            ->willReturn($mockResponse);

        $this->api->setDomainLock($domainName, false);
    }

    public function test_poll_queue_returns_notifications(): void
    {
        $mockResponse = new stdClass();
        $mockResponse->PollQueueResult = [
            'ResultCode' => 200,
            'MessageCount' => 1,
            'QueueItem' => [
                'MessageId' => 'MSG123',
                'Type' => 'DomainRegistered',
                'Message' => 'Domain registration completed',
                'ObjectName' => 'example.com',
                'OrderId' => 'ORDER123',
                'Status' => 'Completed',
                'CreatedDate' => '2023-01-01T12:00:00Z',
            ],
        ];

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->with('PollQueue', $this->anything())
            ->willReturn($mockResponse);

        $result = $this->api->pollQueue();

        $this->assertEquals(200, $result['ResultCode']);
        $this->assertEquals(1, $result['MessageCount']);
        $this->assertEquals('MSG123', $result['QueueItem']['MessageId']);
        $this->assertEquals('DomainRegistered', $result['QueueItem']['Type']);
    }

    public function test_ack_queue_message_sends_proper_request(): void
    {
        $messageId = 'MSG123';

        $mockResponse = new stdClass();
        $mockResponse->AckQueueMessageResult = [
            'ResultCode' => 200,
        ];

        $expectedParams = $this->callback(function ($params) use ($messageId) {
            return $params['request']['QueueMessageId'] === $messageId;
        });

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->with('AckQueueMessage', $expectedParams)
            ->willReturn($mockResponse);

        $this->api->ackQueueMessage($messageId);
    }

    public function test_api_error_response_throws_provision_function_error(): void
    {
        $mockResponse = new stdClass();
        $mockResponse->AvailabilityInfoResult = [
            'ResultCode' => 400,
            'ResultMessage' => 'Invalid domain name',
            'Errors' => ['Domain name is required'],
        ];

        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->willReturn($mockResponse);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Invalid domain name - Domain name is required');

        $this->api->checkDomainAvailability(['']);
    }

    public function test_soap_fault_is_converted_to_provision_function_error(): void
    {
        $this->mockClient->expects($this->once())
            ->method('__soapCall')
            ->willThrowException(new SoapFault('Client', 'Authentication failed'));

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Authentication failed - please check your credentials');

        $this->api->checkDomainAvailability(['test.com']);
    }

    public function test_format_contact_converts_contact_params_correctly(): void
    {
        $contact = $this->createContactParams();

        $reflection = new \ReflectionClass($this->api);
        $method = $reflection->getMethod('formatContact');
        $method->setAccessible(true);

        $result = $method->invoke($this->api, $contact);

        $this->assertEquals('John', $result['FirstName']);
        $this->assertEquals('Doe', $result['LastName']);
        $this->assertEquals('Test Company', $result['OrgName']);
        $this->assertEquals('john@example.com', $result['Email']);
        $this->assertEquals('+1.1234567890', $result['Phone']);
        $this->assertEquals('123 Main St', $result['Address1']);
        $this->assertEquals('New York', $result['City']);
        $this->assertEquals('NY', $result['State']);
        $this->assertEquals('10001', $result['PostalCode']);
        $this->assertEquals('US', $result['CountryCode']);
    }

    public function test_parse_statuses_handles_different_input_types(): void
    {
        $reflection = new \ReflectionClass($this->api);
        $method = $reflection->getMethod('parseStatuses');
        $method->setAccessible(true);

        // Test string input
        $result = $method->invoke($this->api, 'ok');
        $this->assertEquals(['ok'], $result);

        // Test array input
        $result = $method->invoke($this->api, ['ok', 'clientTransferProhibited']);
        $this->assertEquals(['ok', 'clientTransferProhibited'], $result);

        // Test empty input
        $result = $method->invoke($this->api, null);
        $this->assertEquals([], $result);
    }

    public function test_is_domain_locked_detects_lock_statuses(): void
    {
        $reflection = new \ReflectionClass($this->api);
        $method = $reflection->getMethod('isDomainLocked');
        $method->setAccessible(true);

        // Test with lock status
        $result = $method->invoke($this->api, ['clientTransferProhibited']);
        $this->assertTrue($result);

        // Test without lock status
        $result = $method->invoke($this->api, ['ok']);
        $this->assertFalse($result);

        // Test with multiple statuses including lock
        $result = $method->invoke($this->api, ['ok', 'serverDeleteProhibited']);
        $this->assertTrue($result);
    }

    public function test_get_first_name_and_last_name_from_full_name(): void
    {
        $reflection = new \ReflectionClass($this->api);
        $firstNameMethod = $reflection->getMethod('getFirstName');
        $lastNameMethod = $reflection->getMethod('getLastName');
        $firstNameMethod->setAccessible(true);
        $lastNameMethod->setAccessible(true);

        $fullName = 'John Doe Smith';
        $firstName = $firstNameMethod->invoke($this->api, $fullName);
        $lastName = $lastNameMethod->invoke($this->api, $fullName);

        $this->assertEquals('John', $firstName);
        $this->assertEquals('Doe Smith', $lastName);

        // Test single name
        $singleName = 'John';
        $firstName = $firstNameMethod->invoke($this->api, $singleName);
        $lastName = $lastNameMethod->invoke($this->api, $singleName);

        $this->assertEquals('John', $firstName);
        $this->assertEquals('John', $lastName);
    }

    private function createContactParams(): ContactParams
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
}