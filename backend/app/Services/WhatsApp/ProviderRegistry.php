<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;

/**
 * whatsapp_accounts.provider → implementation (config/whatsapp.php → providers)।
 * Tests: app()->instance(...) या config से Fake provider।
 */
class ProviderRegistry
{
    /** @var array<string, WhatsAppProvider> */
    private array $resolved = [];

    public function make(?string $key = null): WhatsAppProvider
    {
        $key ??= (string) config('whatsapp.default_provider');
        $class = config("whatsapp.providers.{$key}");
        if (! is_string($class) || ! class_exists($class)) {
            throw new WhatsAppProviderException("WhatsApp provider [{$key}] is not available.", WhatsAppProviderException::CONFIG);
        }

        return $this->resolved[$key] ??= app($class);
    }

    public function for(WhatsappAccount|WhatsappNumber $model): WhatsAppProvider
    {
        $account = $model instanceof WhatsappNumber ? $model->account : $model;

        return $this->make($account?->provider);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys((array) config('whatsapp.providers'));
    }
}
