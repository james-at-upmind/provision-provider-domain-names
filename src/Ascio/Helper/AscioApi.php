<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Ascio\Helper;

use Carbon\Carbon;
use SoapClient;
use SoapFault;
use SoapHeader;
use Throwable;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\Data\ContactData;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacDomain;
use Upmind\ProvisionProviders\DomainNames\Data\Nameserver;
use Upmind\ProvisionProviders\DomainNames\Data\NameserversResult;
use Upmind\ProvisionProviders\DomainNames\Helper\Utils;
use Upmind\ProvisionProviders\DomainNames\Ascio\Data\Configuration;

/**
 * Ascio SOAP API client.
 */
class AscioApi
{
    /**
     * Contact Types
     */
    public const CONTACT_TYPE_REGISTRANT = 'Registrant';
    public const CONTACT_TYPE_TECH = 'Tech';
    public const CONTACT_TYPE_ADMIN = 'Admin';
    public const CONTACT_TYPE_BILLING = 'Billing';

    /**
     * Order Types
     */
    public const ORDER_TYPE_REGISTER = 'Register';
    public const ORDER_TYPE_TRANSFER = 'Transfer';
    public const ORDER_TYPE_RENEW = 'Renew';
    public const ORDER_TYPE_NAMESERVER_UPDATE = 'NameserverUpdate';
    public const ORDER_TYPE_CONTACT_UPDATE = 'ContactUpdate';
    public const ORDER_TYPE_OWNER_CHANGE = 'OwnerChange';
    public const ORDER_TYPE_REGISTRANT_DETAILS_UPDATE = 'RegistrantDetailsUpdate';
    public const ORDER_TYPE_CHANGE_LOCKS = 'ChangeLocks';
    public const ORDER_TYPE_UPDATE_AUTH_INFO = 'UpdateAuthInfo';

    protected SoapClient $client;
    protected Configuration $configuration;

    public function __construct(SoapClient $client, Configuration $configuration)
    {
        $this->client = $client;
        $this->configuration = $configuration;
    }

    /**
     * Get the WSDL URL based on environment
     */
    public function getWsdlUrl(): string
    {
        return $this->configuration->sandbox
            ? 'https://aws.demo.ascio.com/v3/aws.wsdl'
            : 'https://aws.ascio.com/v3/aws.wsdl';
    }

    /**
     * Create SOAP security header for authentication
     */
    protected function createSecurityHeader(): SoapHeader
    {
        $securityHeaderData = [
            'Account' => $this->configuration->account,
            'Password' => $this->configuration->password,
        ];

        return new SoapHeader(
            'http://www.ascio.com/2013/02',
            'SecurityHeaderDetails',
            $securityHeaderData
        );
    }

    /**
     * Make SOAP request with authentication
     */
    protected function makeRequest(string $method, array $params): array
    {
        try {
            // Set authentication header
            $this->client->__setSoapHeaders($this->createSecurityHeader());

            // Make the SOAP call
            $response = $this->client->__soapCall($method, [$params]);

            return $this->parseResponse($response, $method);
        } catch (SoapFault $e) {
            throw $this->handleSoapException($e);
        } catch (Throwable $e) {
            throw new ProvisionFunctionError('Unexpected API Error: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Parse SOAP response and handle errors
     */
    protected function parseResponse($response, string $method): array
    {
        if (!$response) {
            throw new ProvisionFunctionError('Empty response from API');
        }

        // Convert stdClass to array for easier handling
        $responseArray = json_decode(json_encode($response), true);

        // Check for result field based on method
        $resultField = $method . 'Result';
        if (!isset($responseArray[$resultField])) {
            throw new ProvisionFunctionError('Invalid response structure');
        }

        $result = $responseArray[$resultField];

        // Check for API errors
        if (isset($result['ResultCode']) && $result['ResultCode'] !== 200) {
            $errorMessage = $result['ResultMessage'] ?? 'Unknown API error';
            $errors = $result['Errors'] ?? [];
            
            if (!empty($errors)) {
                $errorDetails = is_array($errors) ? implode(', ', $errors) : $errors;
                $errorMessage .= ' - ' . $errorDetails;
            }

            throw new ProvisionFunctionError($errorMessage);
        }

        return $result;
    }

    /**
     * Handle SOAP exceptions
     */
    protected function handleSoapException(SoapFault $e): ProvisionFunctionError
    {
        $message = 'SOAP API Error: ' . $e->getMessage();
        
        if (strpos($e->getMessage(), 'Authentication failed') !== false) {
            $message = 'Authentication failed - please check your credentials';
        } elseif (strpos($e->getMessage(), 'Could not connect') !== false) {
            $message = 'Could not connect to Ascio API';
        }

        return new ProvisionFunctionError($message, 0, $e);
    }

    /**
     * Check domain availability
     */
    public function checkDomainAvailability(array $domains): array
    {
        $dacDomains = [];

        foreach ($domains as $domain) {
            $params = [
                'request' => [
                    'DomainName' => $domain,
                ]
            ];

            try {
                $result = $this->makeRequest('AvailabilityInfo', $params);
                
                $dacDomains[] = DacDomain::create([
                    'domain' => $domain,
                    'description' => $result['Message'] ?? '',
                    'tld' => Utils::getTld($domain),
                    'can_register' => $result['Available'] ?? false,
                    'can_transfer' => !($result['Available'] ?? true),
                    'is_premium' => $result['IsPremium'] ?? false,
                ]);
            } catch (Throwable $e) {
                // If availability check fails, assume domain is not available
                $dacDomains[] = DacDomain::create([
                    'domain' => $domain,
                    'description' => 'Availability check failed: ' . $e->getMessage(),
                    'tld' => Utils::getTld($domain),
                    'can_register' => false,
                    'can_transfer' => false,
                    'is_premium' => false,
                ]);
            }
        }

        return $dacDomains;
    }

    /**
     * Create a domain registration order
     */
    public function registerDomain(
        string $domainName,
        int $period,
        array $contacts,
        array $nameservers
    ): array {
        $orderRequest = [
            'Type' => self::ORDER_TYPE_REGISTER,
            'Period' => $period,
            'Domain' => [
                'DomainName' => $domainName,
                'Registrant' => $this->formatContact($contacts[self::CONTACT_TYPE_REGISTRANT]),
                'AdminContact' => $this->formatContact($contacts[self::CONTACT_TYPE_ADMIN]),
                'TechContact' => $this->formatContact($contacts[self::CONTACT_TYPE_TECH]),
                'BillingContact' => $this->formatContact($contacts[self::CONTACT_TYPE_BILLING]),
                'NameServers' => $this->formatNameservers($nameservers),
            ]
        ];

        $params = ['request' => $orderRequest];

        return $this->makeRequest('CreateOrder', $params);
    }

    /**
     * Create a domain transfer order
     */
    public function transferDomain(
        string $domainName,
        string $authCode,
        array $contacts
    ): array {
        $orderRequest = [
            'Type' => self::ORDER_TYPE_TRANSFER,
            'Domain' => [
                'DomainName' => $domainName,
                'AuthCode' => $authCode,
                'Registrant' => $this->formatContact($contacts[self::CONTACT_TYPE_REGISTRANT]),
                'AdminContact' => $this->formatContact($contacts[self::CONTACT_TYPE_ADMIN]),
                'TechContact' => $this->formatContact($contacts[self::CONTACT_TYPE_TECH]),
                'BillingContact' => $this->formatContact($contacts[self::CONTACT_TYPE_BILLING]),
            ]
        ];

        $params = ['request' => $orderRequest];

        return $this->makeRequest('CreateOrder', $params);
    }

    /**
     * Create a domain renewal order
     */
    public function renewDomain(string $domainName, int $period): array
    {
        $orderRequest = [
            'Type' => self::ORDER_TYPE_RENEW,
            'Period' => $period,
            'Domain' => [
                'DomainName' => $domainName,
            ]
        ];

        $params = ['request' => $orderRequest];

        return $this->makeRequest('CreateOrder', $params);
    }

    /**
     * Get domain information
     */
    public function getDomainInfo(string $domainName): array
    {
        $params = [
            'request' => [
                'DomainName' => $domainName,
            ]
        ];

        $result = $this->makeRequest('GetDomain', $params);
        
        if (!isset($result['Domain'])) {
            throw new ProvisionFunctionError('Domain not found');
        }

        $domain = $result['Domain'];

        return [
            'id' => $domain['DomainHandle'] ?? null,
            'domain' => $domain['DomainName'] ?? $domainName,
            'statuses' => $this->parseStatuses($domain['Status'] ?? []),
            'locked' => $this->isDomainLocked($domain['Status'] ?? []),
            'registrant' => $this->parseContact($domain['Registrant'] ?? []),
            'tech' => $this->parseContact($domain['TechContact'] ?? []),
            'admin' => $this->parseContact($domain['AdminContact'] ?? []),
            'billing' => $this->parseContact($domain['BillingContact'] ?? []),
            'ns' => $this->parseNameservers($domain['NameServers'] ?? []),
            'created_at' => $this->parseDate($domain['CreatedDate'] ?? null),
            'updated_at' => $this->parseDate($domain['ModifiedDate'] ?? null),
            'expires_at' => $this->parseDate($domain['ExpireDate'] ?? null),
        ];
    }

    /**
     * Update domain nameservers
     */
    public function updateNameservers(string $domainName, array $nameservers): NameserversResult
    {
        $orderRequest = [
            'Type' => self::ORDER_TYPE_NAMESERVER_UPDATE,
            'Domain' => [
                'DomainName' => $domainName,
                'NameServers' => $this->formatNameservers($nameservers),
            ]
        ];

        $params = ['request' => $orderRequest];

        $this->makeRequest('CreateOrder', $params);

        return NameserversResult::create([
            'ns' => $this->normalizeNameservers($nameservers)
        ]);
    }

    /**
     * Update domain contacts
     */
    public function updateRegistrantContact(string $domainName, ContactParams $contact): ContactData
    {
        $orderRequest = [
            'Type' => self::ORDER_TYPE_REGISTRANT_DETAILS_UPDATE,
            'Domain' => [
                'DomainName' => $domainName,
                'Registrant' => $this->formatContact($contact),
            ]
        ];

        $params = ['request' => $orderRequest];

        $this->makeRequest('CreateOrder', $params);

        return $this->parseContactParams($contact);
    }

    /**
     * Set domain lock status
     */
    public function setDomainLock(string $domainName, bool $lock): void
    {
        $orderRequest = [
            'Type' => self::ORDER_TYPE_CHANGE_LOCKS,
            'Domain' => [
                'DomainName' => $domainName,
                'Status' => $lock ? ['clientTransferProhibited'] : [],
            ]
        ];

        $params = ['request' => $orderRequest];

        $this->makeRequest('CreateOrder', $params);
    }

    /**
     * Get domain auth code
     */
    public function getDomainAuthCode(string $domainName): string
    {
        $domainInfo = $this->getDomainInfo($domainName);
        
        if (empty($domainInfo['auth_code'])) {
            // If not available in domain info, we might need to request it via order
            $orderRequest = [
                'Type' => self::ORDER_TYPE_UPDATE_AUTH_INFO,
                'Domain' => [
                    'DomainName' => $domainName,
                ]
            ];

            $params = ['request' => $orderRequest];
            $result = $this->makeRequest('CreateOrder', $params);

            return $result['AuthCode'] ?? '';
        }

        return $domainInfo['auth_code'];
    }

    /**
     * Poll for messages/notifications
     */
    public function pollQueue(): array
    {
        $params = ['request' => []];

        return $this->makeRequest('PollQueue', $params);
    }

    /**
     * Acknowledge a queue message
     */
    public function ackQueueMessage(string $messageId): void
    {
        $params = [
            'request' => [
                'QueueMessageId' => $messageId,
            ]
        ];

        $this->makeRequest('AckQueueMessage', $params);
    }

    /**
     * Format contact data for API
     */
    protected function formatContact(ContactParams $contact): array
    {
        return [
            'FirstName' => $contact->name ? $this->getFirstName($contact->name) : '',
            'LastName' => $contact->name ? $this->getLastName($contact->name) : '',
            'OrgName' => $contact->organisation ?? '',
            'Address1' => $contact->address1 ?? '',
            'Address2' => '',
            'City' => $contact->city ?? '',
            'State' => $contact->state ?? '',
            'PostalCode' => $contact->postcode ?? '',
            'CountryCode' => $contact->country_code ?? '',
            'Email' => $contact->email ?? '',
            'Phone' => $contact->phone ?? '',
            'Fax' => '',
        ];
    }

    /**
     * Format nameservers for API
     */
    protected function formatNameservers(array $nameservers): array
    {
        $formattedNs = [];

        foreach ($nameservers as $ns) {
            $formattedNs[] = [
                'HostName' => $ns,
                'IpAddress' => '', // Ascio may support glue records
            ];
        }

        return $formattedNs;
    }

    /**
     * Parse API contact response
     */
    protected function parseContact(array $contactData): ContactData
    {
        return ContactData::create([
            'id' => $contactData['Handle'] ?? null,
            'name' => trim(($contactData['FirstName'] ?? '') . ' ' . ($contactData['LastName'] ?? '')),
            'organisation' => $contactData['OrgName'] ?? null,
            'email' => $contactData['Email'] ?? null,
            'phone' => $contactData['Phone'] ?? null,
            'address1' => $contactData['Address1'] ?? null,
            'city' => $contactData['City'] ?? null,
            'state' => $contactData['State'] ?? null,
            'postcode' => $contactData['PostalCode'] ?? null,
            'country_code' => $contactData['CountryCode'] ?? null,
        ]);
    }

    /**
     * Parse contact params to ContactData
     */
    protected function parseContactParams(ContactParams $contact): ContactData
    {
        return ContactData::create([
            'name' => $contact->name,
            'organisation' => $contact->organisation,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'address1' => $contact->address1,
            'city' => $contact->city,
            'state' => $contact->state,
            'postcode' => $contact->postcode,
            'country_code' => $contact->country_code,
        ]);
    }

    /**
     * Parse nameservers from API response
     */
    protected function parseNameservers(array $nameservers): array
    {
        $parsed = [];

        foreach ($nameservers as $ns) {
            if (isset($ns['HostName'])) {
                $parsed[] = Nameserver::create([
                    'host' => $ns['HostName'],
                    'ip' => $ns['IpAddress'] ?? null,
                ]);
            }
        }

        return $parsed;
    }

    /**
     * Normalize nameserver array to Nameserver objects
     */
    protected function normalizeNameservers(array $nameservers): array
    {
        $normalized = [];

        foreach ($nameservers as $ns) {
            $normalized[] = Nameserver::create([
                'host' => is_string($ns) ? $ns : ($ns['host'] ?? $ns),
                'ip' => is_array($ns) ? ($ns['ip'] ?? null) : null,
            ]);
        }

        return $normalized;
    }

    /**
     * Parse domain statuses
     */
    protected function parseStatuses($statuses): array
    {
        if (is_string($statuses)) {
            return [$statuses];
        }

        if (is_array($statuses)) {
            return array_values($statuses);
        }

        return [];
    }

    /**
     * Check if domain is locked
     */
    protected function isDomainLocked(array $statuses): bool
    {
        $lockStatuses = [
            'clientTransferProhibited',
            'clientUpdateProhibited',
            'clientDeleteProhibited',
            'serverTransferProhibited',
            'serverUpdateProhibited',
            'serverDeleteProhibited',
        ];

        foreach ($statuses as $status) {
            if (in_array($status, $lockStatuses, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parse date from API response
     */
    protected function parseDate($date): ?Carbon
    {
        if (empty($date)) {
            return null;
        }

        try {
            return Carbon::parse($date);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Get first name from full name
     */
    protected function getFirstName(string $fullName): string
    {
        $parts = explode(' ', trim($fullName), 2);
        return $parts[0] ?? '';
    }

    /**
     * Get last name from full name
     */
    protected function getLastName(string $fullName): string
    {
        $parts = explode(' ', trim($fullName), 2);
        return $parts[1] ?? $parts[0];
    }
}