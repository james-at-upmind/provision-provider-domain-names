<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Ascio;

use SoapClient;
use SoapFault;
use Throwable;
use Upmind\ProvisionBase\Provider\Contract\ProviderInterface;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionBase\Provider\DataSet\AboutData;
use Upmind\ProvisionBase\Provider\DataSet\ResultData;
use Upmind\ProvisionProviders\DomainNames\Category as DomainNames;
use Upmind\ProvisionProviders\DomainNames\Data\ContactResult;
use Upmind\ProvisionProviders\DomainNames\Data\DacParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacResult;
use Upmind\ProvisionProviders\DomainNames\Data\DomainInfoParams;
use Upmind\ProvisionProviders\DomainNames\Data\DomainResult;
use Upmind\ProvisionProviders\DomainNames\Data\EppCodeResult;
use Upmind\ProvisionProviders\DomainNames\Data\EppParams;
use Upmind\ProvisionProviders\DomainNames\Data\IpsTagParams;
use Upmind\ProvisionProviders\DomainNames\Data\LockParams;
use Upmind\ProvisionProviders\DomainNames\Data\NameserversResult;
use Upmind\ProvisionProviders\DomainNames\Data\PollParams;
use Upmind\ProvisionProviders\DomainNames\Data\PollResult;
use Upmind\ProvisionProviders\DomainNames\Data\RegisterDomainParams;
use Upmind\ProvisionProviders\DomainNames\Data\AutoRenewParams;
use Upmind\ProvisionProviders\DomainNames\Data\RenewParams;
use Upmind\ProvisionProviders\DomainNames\Data\TransferParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateDomainContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateNameserversParams;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusParams;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusResult;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationParams;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationResult;
use Upmind\ProvisionProviders\DomainNames\Data\SetGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\RemoveGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\GlueRecordsResult;
use Upmind\ProvisionProviders\DomainNames\Data\StatusResult;
use Upmind\ProvisionProviders\DomainNames\Ascio\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\Ascio\Helper\AscioApi;
use Upmind\ProvisionProviders\DomainNames\Helper\Utils;
use Illuminate\Support\Arr;

/**
 * Ascio domain name provider.
 */
class Provider extends DomainNames implements ProviderInterface
{
    protected Configuration $configuration;
    protected ?AscioApi $api = null;

    public function __construct(Configuration $configuration)
    {
        $this->configuration = $configuration;
    }

    public static function aboutProvider(): AboutData
    {
        return AboutData::create()
            ->setName('Ascio')
            ->setDescription('Register, transfer, renew and manage domain names with Ascio')
            ->setLogoUrl('https://api.upmind.io/images/logos/provision/ascio-logo@2x.png');
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function domainAvailabilityCheck(DacParams $params): DacResult
    {
        $sld = Utils::normalizeSld($params->sld);

        $domains = array_map(
            fn($tld) => $sld . "." . Utils::normalizeTld($tld),
            $params->tlds
        );

        try {
            $dacDomains = $this->api()->checkDomainAvailability($domains);

            return DacResult::create([
                'domains' => $dacDomains,
            ]);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function poll(PollParams $params): PollResult
    {
        try {
            $result = $this->api()->pollQueue();

            $notifications = [];

            if (isset($result['QueueItem'])) {
                $item = $result['QueueItem'];
                
                $notifications[] = [
                    'id' => $item['MessageId'] ?? null,
                    'type' => $item['Type'] ?? 'notification',
                    'message' => $item['Message'] ?? '',
                    'domain' => $item['ObjectName'] ?? null,
                    'created_at' => isset($item['CreatedDate']) 
                        ? Utils::parseDate($item['CreatedDate']) 
                        : null,
                    'extra_info' => [
                        'order_id' => $item['OrderId'] ?? null,
                        'status' => $item['Status'] ?? null,
                    ],
                ];

                // Acknowledge the message
                if (!empty($item['MessageId'])) {
                    $this->api()->ackQueueMessage($item['MessageId']);
                }
            }

            return PollResult::create([
                'count_remaining' => $result['MessageCount'] ?? 0,
                'notifications' => $notifications,
            ]);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function register(RegisterDomainParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        $this->checkRegisterParams($params);

        try {
            // Check availability first (unless in sandbox mode)
            if (!$this->configuration->sandbox) {
                $checkResult = $this->api()->checkDomainAvailability([$domainName]);
                if (empty($checkResult) || !$checkResult[0]->can_register) {
                    $this->errorResult('This domain is not available to register');
                }
            }

            $contacts = [
                AscioApi::CONTACT_TYPE_REGISTRANT => $params->registrant->register,
                AscioApi::CONTACT_TYPE_ADMIN => $params->admin->register,
                AscioApi::CONTACT_TYPE_TECH => $params->tech->register,
                AscioApi::CONTACT_TYPE_BILLING => $params->billing->register,
            ];

            $this->api()->registerDomain(
                $domainName,
                intval($params->renew_years),
                $contacts,
                $params->nameservers->pluckHosts()
            );

            return $this->_getInfo($domainName, sprintf('Domain %s registration initiated successfully!', $domainName));
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function transfer(TransferParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);
        $eppCode = $params->epp_code ?: '';

        if (empty($eppCode)) {
            $this->errorResult('EPP/Auth code is required for domain transfer');
        }

        try {
            // Check if domain is already in account
            try {
                return $this->_getInfo($domainName, 'Domain already active in registrar account');
            } catch (Throwable $e) {
                // Domain not in account - continue with transfer
            }

            if (!Arr::has($params, 'registrant.register')) {
                $this->errorResult('Registrant contact data is required for transfer!');
            }

            $contacts = array_filter([
                AscioApi::CONTACT_TYPE_REGISTRANT => $params->registrant->register ?? null,
                AscioApi::CONTACT_TYPE_ADMIN => $params->admin->register ?? null,
                AscioApi::CONTACT_TYPE_TECH => $params->tech->register ?? null,
                AscioApi::CONTACT_TYPE_BILLING => $params->billing->register ?? null,
            ]);

            $result = $this->api()->transferDomain($domainName, $eppCode, $contacts);

            $this->errorResult(sprintf('Transfer for %s domain successfully initiated!', $domainName), [
                'order_id' => $result['OrderId'] ?? null
            ]);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function renew(RenewParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $this->api()->renewDomain($domainName, intval($params->renew_years));
            
            return $this->_getInfo($domainName, sprintf('Renewal for %s domain was successful!', $domainName));
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function getInfo(DomainInfoParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            return $this->_getInfo($domainName, 'Domain data obtained');
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function updateRegistrantContact(UpdateDomainContactParams $params): ContactResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $contact = $this->api()->updateRegistrantContact($domainName, $params->contact);

            return ContactResult::create($contact);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function updateNameservers(UpdateNameserversParams $params): NameserversResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $result = $this->api()->updateNameservers($domainName, $params->pluckHosts());

            return $result->setMessage(sprintf('Name servers for %s domain were updated!', $domainName));
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function setLock(LockParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);
        $lock = !!$params->lock;

        try {
            $this->api()->setDomainLock($domainName, $lock);

            return $this->_getInfo($domainName, sprintf("Domain lock %s!", $lock ? 'enabled' : 'disabled'));
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function setAutoRenew(AutoRenewParams $params): DomainResult
    {
        $this->errorResult('Auto-renewal management is not supported for Ascio domains');
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function getEppCode(EppParams $params): EppCodeResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $eppCode = $this->api()->getDomainAuthCode($domainName);

            if (empty($eppCode)) {
                $this->errorResult('Unable to obtain EPP code for this domain!');
            }

            return EppCodeResult::create([
                'epp_code' => $eppCode,
            ])->setMessage('EPP/Auth code obtained');
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function updateIpsTag(IpsTagParams $params): ResultData
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function getVerificationStatus(VerificationStatusParams $params): VerificationStatusResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function resendVerificationEmail(ResendVerificationParams $params): ResendVerificationResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function setGlueRecord(SetGlueRecordParams $params): GlueRecordsResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function removeGlueRecord(RemoveGlueRecordParams $params): GlueRecordsResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @throws ProvisionFunctionError
     */
    public function getStatus(DomainInfoParams $params): StatusResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $domainInfo = $this->api()->getDomainInfo($domainName);

            // Normalize status based on common patterns
            $status = StatusResult::STATUS_ACTIVE;
            $statuses = $domainInfo['statuses'] ?? [];

            if (in_array('expired', $statuses) || in_array('pendingDelete', $statuses)) {
                $status = StatusResult::STATUS_EXPIRED;
            } elseif (in_array('transferredAway', $statuses) || in_array('clientTransferProhibited', $statuses)) {
                $status = StatusResult::STATUS_TRANSFERRED_AWAY;
            } elseif (in_array('cancelled', $statuses) || in_array('deleted', $statuses)) {
                $status = StatusResult::STATUS_CANCELLED;
            }

            return StatusResult::create()
                ->setStatus($status)
                ->setExpiresAt($domainInfo['expires_at'])
                ->setRawStatuses($statuses);
        } catch (Throwable $e) {
            return StatusResult::create()
                ->setStatus(StatusResult::STATUS_UNKNOWN)
                ->setExpiresAt(null)
                ->setRawStatuses([]);
        }
    }

    /**
     * Get domain info and return as DomainResult
     *
     * @throws ProvisionFunctionError
     */
    protected function _getInfo(string $domainName, string $message): DomainResult
    {
        $domainInfo = $this->api()->getDomainInfo($domainName);

        return DomainResult::create($domainInfo)->setMessage($message);
    }

    /**
     * Check registration parameters
     *
     * @throws ProvisionFunctionError
     */
    protected function checkRegisterParams(RegisterDomainParams $params): void
    {
        if (!Arr::has($params, 'registrant.register')) {
            $this->errorResult('Registrant contact data is required!');
        }

        if (!Arr::has($params, 'tech.register')) {
            $this->errorResult('Tech contact data is required!');
        }

        if (!Arr::has($params, 'admin.register')) {
            $this->errorResult('Admin contact data is required!');
        }

        if (!Arr::has($params, 'billing.register')) {
            $this->errorResult('Billing contact data is required!');
        }
    }

    /**
     * Handle exceptions and convert to ProvisionFunctionError
     *
     * @throws ProvisionFunctionError
     */
    protected function handleException(Throwable $e): void
    {
        if (!$e instanceof ProvisionFunctionError) {
            $e = new ProvisionFunctionError('Unexpected Provider Error: ' . $e->getMessage(), $e->getCode(), $e);
        }

        throw $e;
    }

    /**
     * Get API instance
     */
    protected function api(): AscioApi
    {
        if (isset($this->api)) {
            return $this->api;
        }

        // Set timeout for SOAP connection
        $defaultTimeout = ini_set("default_socket_timeout", "10");

        try {
            $wsdlUrl = $this->configuration->sandbox 
                ? 'https://aws.demo.ascio.com/v3/aws.wsdl'
                : 'https://aws.ascio.com/v3/aws.wsdl';

            $client = new SoapClient($wsdlUrl, [
                'trace' => true,
                'exceptions' => true,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'soap_version' => SOAP_1_1,
                'connection_timeout' => 10,
                'user_agent' => 'Upmind/ProvisionProviders/DomainNames/AscioApi',
            ]);

            return $this->api = new AscioApi($client, $this->configuration);
        } catch (SoapFault $e) {
            if (strpos($e->getMessage(), 'Parsing WSDL') !== false) {
                throw new ProvisionFunctionError('Failed to connect to Ascio API - WSDL parsing error', 0, $e);
            }
            
            throw new ProvisionFunctionError('SOAP connection error: ' . $e->getMessage(), 0, $e);
        } catch (Throwable $e) {
            throw new ProvisionFunctionError('Unexpected API connection error: ' . $e->getMessage(), 0, $e);
        } finally {
            if ($defaultTimeout !== false) {
                ini_set("default_socket_timeout", $defaultTimeout);
            }
        }
    }
}