<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Ascio\Data;

use Upmind\ProvisionBase\Provider\DataSet\DataSet;
use Upmind\ProvisionBase\Provider\DataSet\Rules;

/**
 * Ascio API configuration.
 *
 * @property-read string $account Account/Username for authentication
 * @property-read string $password Password for authentication  
 * @property-read bool|null $sandbox Whether to use sandbox/OTE environment
 */
class Configuration extends DataSet
{
    public static function rules(): Rules
    {
        return new Rules([
            'account' => ['required', 'string'],
            'password' => ['required', 'string'],
            'sandbox' => ['nullable', 'boolean'],
        ]);
    }
}