<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\Ascio\Data;

use Upmind\ProvisionProviders\DomainNames\Ascio\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;
use Illuminate\Validation\ValidationException;

class ConfigurationTest extends TestCase
{
    public function test_configuration_validates_required_fields(): void
    {
        $this->expectException(ValidationException::class);

        new Configuration([
            // Missing required fields
        ]);
    }

    public function test_configuration_validates_account_field(): void
    {
        $this->expectException(ValidationException::class);

        new Configuration([
            'account' => '', // Empty string should fail
            'password' => 'valid-password',
        ]);
    }

    public function test_configuration_validates_password_field(): void
    {
        $this->expectException(ValidationException::class);

        new Configuration([
            'account' => 'valid-account',
            'password' => '', // Empty string should fail
        ]);
    }

    public function test_configuration_accepts_valid_data(): void
    {
        $config = new Configuration([
            'account' => 'test-account',
            'password' => 'test-password',
            'sandbox' => true,
        ]);

        $this->assertEquals('test-account', $config->account);
        $this->assertEquals('test-password', $config->password);
        $this->assertTrue($config->sandbox);
    }

    public function test_configuration_accepts_null_sandbox(): void
    {
        $config = new Configuration([
            'account' => 'test-account',
            'password' => 'test-password',
            'sandbox' => null,
        ]);

        $this->assertEquals('test-account', $config->account);
        $this->assertEquals('test-password', $config->password);
        $this->assertNull($config->sandbox);
    }

    public function test_configuration_accepts_missing_sandbox_field(): void
    {
        $config = new Configuration([
            'account' => 'test-account',
            'password' => 'test-password',
            // sandbox field omitted
        ]);

        $this->assertEquals('test-account', $config->account);
        $this->assertEquals('test-password', $config->password);
        $this->assertNull($config->sandbox);
    }

    public function test_configuration_accepts_boolean_sandbox_values(): void
    {
        // Test true
        $config = new Configuration([
            'account' => 'test-account',
            'password' => 'test-password',
            'sandbox' => true,
        ]);
        $this->assertTrue($config->sandbox);

        // Test false
        $config = new Configuration([
            'account' => 'test-account',
            'password' => 'test-password',
            'sandbox' => false,
        ]);
        $this->assertFalse($config->sandbox);
    }

    public function test_configuration_rejects_invalid_sandbox_type(): void
    {
        $this->expectException(ValidationException::class);

        new Configuration([
            'account' => 'test-account',
            'password' => 'test-password',
            'sandbox' => 'invalid-boolean-value',
        ]);
    }

    public function test_configuration_rules_return_correct_validation_rules(): void
    {
        $rules = Configuration::rules();

        $this->assertArrayHasKey('account', $rules->toArray());
        $this->assertArrayHasKey('password', $rules->toArray());
        $this->assertArrayHasKey('sandbox', $rules->toArray());

        $accountRules = $rules->toArray()['account'];
        $passwordRules = $rules->toArray()['password'];
        $sandboxRules = $rules->toArray()['sandbox'];

        $this->assertContains('required', $accountRules);
        $this->assertContains('string', $accountRules);
        $this->assertContains('required', $passwordRules);
        $this->assertContains('string', $passwordRules);
        $this->assertContains('nullable', $sandboxRules);
        $this->assertContains('boolean', $sandboxRules);
    }
}