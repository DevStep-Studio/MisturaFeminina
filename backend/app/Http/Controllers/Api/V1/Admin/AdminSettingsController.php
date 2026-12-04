<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\AI\Services\GoogleProductSearchService;
use App\Domain\Payments\Services\PaymentSettings;
use App\Domain\Security\Services\AuditLogger;
use App\Domain\Settings\Services\StoreSettingsService;
use App\Domain\Settings\Support\PublicStoreContact;
use App\Domain\Shipping\Providers\CorreiosProvider;
use App\Http\Controllers\Controller;
use App\Models\IntegrationSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;

class AdminSettingsController extends Controller
{
    public function __construct(
        private readonly StoreSettingsService $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function showStore(): JsonResponse
    {
        return response()->json(['data' => $this->settings->getPublicConfig()]);
    }

    public function updateStore(Request $request): JsonResponse
    {
        $allowedKeys = array_keys(StoreSettingsService::defaults());
        $request->validate(['payment_provider' => ['sometimes', Rule::in(['mercadopago', 'plupag', 'asaas'])]]);
        $payload = $request->only($allowedKeys);

        if ($payload === []) {
            return response()->json(['message' => 'Nenhuma configuração válida enviada.'], 422);
        }

        $contactErrors = $this->invalidContactFields($payload);
        if ($contactErrors !== []) {
            return response()->json([
                'message' => implode(' ', array_merge(...array_values($contactErrors))),
                'errors' => $contactErrors,
            ], 422);
        }

        $this->settings->setMany($payload, 'storefront', true);
        $this->audit->record('settings.store_updated', $request->user(), 'store_setting', null, null, ['keys' => array_keys($payload)], $request);

        return response()->json(['data' => $this->settings->getPublicConfig()]);
    }

    /**
     * Dados institucionais exibidos ao cliente não podem ser de exemplo.
     * Campo vazio é aceito (fica oculto na loja).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, list<string>>
     */
    private function invalidContactFields(array $payload): array
    {
        $checks = [
            'cnpj' => [fn ($v) => PublicStoreContact::cnpj($v), 'CNPJ inválido: informe o CNPJ real da empresa (14 dígitos) ou deixe vazio.'],
            'email' => [fn ($v) => PublicStoreContact::email($v), 'E-mail de atendimento inválido ou de teste (.local, example).'],
            'phone' => [fn ($v) => PublicStoreContact::phone($v), 'Telefone inválido ou fictício: use DDD + número.'],
            'whatsapp_number' => [fn ($v) => PublicStoreContact::whatsapp($v), 'WhatsApp inválido ou fictício: use DDD + número.'],
            'address' => [fn ($v) => PublicStoreContact::text($v), 'Endereço comercial ainda é um texto de exemplo.'],
            'company_legal_name' => [fn ($v) => PublicStoreContact::text($v), 'Razão social ainda é um texto de exemplo.'],
        ];
        $errors = [];
        foreach ($checks as $key => [$normalize, $message]) {
            if (! array_key_exists($key, $payload)) {
                continue;
            }
            $raw = trim((string) $payload[$key]);
            if ($raw !== '' && $normalize($raw) === '') {
                $errors[$key] = [$message];
            }
        }

        return $errors;
    }

    public function listIntegrations(): JsonResponse
    {
        $providers = ['mercadopago', 'plupag', 'asaas', 'melhorenvio', 'correios', 'smtp', 'analytics', 'openai', 'google_search'];
        $existing = IntegrationSetting::query()->get()->keyBy('provider');

        $settings = app(PaymentSettings::class);
        $list = array_map(function (string $provider) use ($existing, $settings): array {
            /** @var IntegrationSetting|null $row */
            $row = $existing->get($provider);
            $hasCreds = is_array($row?->encrypted_credentials) && count(array_filter($row->encrypted_credentials)) > 0;
            $credKeys = is_array($row?->encrypted_credentials) ? array_keys(array_filter($row->encrypted_credentials)) : [];

            if ($provider === 'google_search') {
                $gs = app(GoogleProductSearchService::class)->connectionStatus();
                $hasCreds = (bool) $gs['has_credentials'];
                if ($hasCreds && $credKeys === []) {
                    $credKeys = ['env'];
                }
            }

            return [
                'provider' => $provider,
                'environment' => $settings->get($provider, 'environment', 'sandbox'),
                'public_config' => $row ? $row->public_config : [],
                'is_active' => (bool) $settings->get($provider, 'enabled', $hasCreds),
                'has_credentials' => $hasCreds,
                'credential_keys' => $credKeys,
                'last_healthcheck_at' => $row?->last_healthcheck_at?->toIso8601String(),
                'last_healthcheck_status' => $row?->last_healthcheck_status,
            ];
        }, $providers);

        return response()->json(['data' => $list]);
    }

    public function updateIntegration(Request $request, string $provider): JsonResponse
    {
        if (! in_array($provider, ['mercadopago', 'plupag', 'asaas', 'melhorenvio', 'correios', 'smtp', 'analytics', 'openai', 'google_search'], true)) {
            return response()->json(['message' => 'Provedor inválido.'], 404);
        }

        $validated = $request->validate([
            'environment' => ['required', Rule::in(['sandbox', 'production'])],
            'public_config' => ['nullable', 'array'],
            'credentials' => ['nullable', 'array'],
            'is_active' => ['boolean'],
        ]);

        $publicKeys = match ($provider) {
            'correios' => ['origin_zip', 'services'],
            'mercadopago', 'plupag' => ['public_key'],
            'openai' => ['base_url', 'support_model', 'catalog_model', 'replenishment_model'],
            'google_search' => ['driver', 'engine_id', 'serper_base_url'],
            default => [],
        };
        $secretKeys = match ($provider) {
            'mercadopago' => ['access_token', 'webhook_secret'],
            'plupag' => ['api_key', 'api_secret', 'webhook_secret'],
            'asaas' => ['api_key', 'webhook_token'],
            'correios' => ['username', 'password', 'card', 'contract', 'regional'],
            'openai' => ['api_key', 'organization'],
            'google_search' => ['serper_api_key', 'api_key', 'engine_id'],
            default => ['token', 'access_token'],
        };
        abort_if(array_diff(array_keys($validated['public_config'] ?? []), $publicKeys) !== [] || array_diff(array_keys($validated['credentials'] ?? []), $secretKeys) !== [], 422, 'Campos de integração inválidos.');
        $setting = IntegrationSetting::query()->firstOrNew(['provider' => $provider]);
        $currentCreds = is_array($setting->encrypted_credentials) ? $setting->encrypted_credentials : [];

        if (! empty($validated['credentials'])) {
            foreach ($validated['credentials'] as $k => $v) {
                if (is_string($v) && trim($v) !== '') {
                    $currentCreds[$k] = trim($v);
                }
            }
        }

        $setting->fill([
            'environment' => $validated['environment'],
            'public_config' => $validated['public_config'] ?? ($setting->public_config ?? []),
            'encrypted_credentials' => $currentCreds,
            'is_active' => (bool) ($validated['is_active'] ?? $setting->is_active ?? true),
        ]);
        $setting->save();

        $this->settings->forgetCache();
        $this->audit->record('integration.updated', $request->user(), 'integration_setting', $setting->id, null, [
            'provider' => $provider,
            'environment' => $setting->environment,
            'is_active' => $setting->is_active,
        ], $request);

        return response()->json([
            'data' => [
                'provider' => $setting->provider,
                'environment' => $setting->environment,
                'public_config' => $setting->public_config,
                'is_active' => $setting->is_active,
                'has_credentials' => count(array_filter($currentCreds)) > 0,
                'credential_keys' => array_keys(array_filter($currentCreds)),
            ],
        ]);
    }

    public function healthcheckIntegration(string $provider): JsonResponse
    {
        $setting = IntegrationSetting::query()->where('provider', $provider)->first();
        $status = 'not_configured';

        if ($provider === 'asaas') {
            $settings = app(PaymentSettings::class);
            $key = $settings->get('asaas', 'api_key');
            if ($key) {
                $base = $settings->get('asaas', 'environment') === 'production' ? 'https://api.asaas.com/v3' : 'https://api-sandbox.asaas.com/v3';
                $resp = Http::timeout(6)->withHeaders(['access_token' => $key, 'User-Agent' => 'MisturaFeminina/1.0'])->get($base.'/customers', ['limit' => 1]);
                $status = $resp->successful() ? 'connected' : 'error_http_'.$resp->status();
            }
        } elseif ($provider === 'correios') {
            $status = app(CorreiosProvider::class)->isConfigured() ? 'configured' : 'not_configured';
        } elseif ($provider === 'mercadopago') {
            $token = $setting?->encrypted_credentials['access_token'] ?? config('services.mercadopago.access_token');
            if (is_string($token) && $token !== '') {
                $resp = Http::timeout(6)->withToken($token)->get('https://api.mercadopago.com/users/me');
                $status = $resp->successful() ? 'connected' : 'error_http_'.$resp->status();
            }
        } elseif ($provider === 'plupag') {
            $apiKey = $setting?->encrypted_credentials['api_key'] ?? config('checkout.plupag.api_key');
            $apiSecret = $setting?->encrypted_credentials['api_secret'] ?? config('checkout.plupag.api_secret');
            if (is_string($apiKey) && is_string($apiSecret) && $apiKey !== '' && $apiSecret !== '') {
                $resp = Http::timeout(6)->withHeaders([
                    'x-api-key' => $apiKey,
                    'x-api-secret' => $apiSecret,
                ])->get('https://api.plupag.com.br/v1/invoices/recipient', ['limit' => 1]);
                $status = $resp->successful() ? 'connected' : 'error_http_'.$resp->status();
            }
        } elseif ($provider === 'melhorenvio') {
            $token = $setting?->encrypted_credentials['access_token'] ?? $setting?->encrypted_credentials['token'] ?? config('services.melhor_envio.token');
            if (is_string($token) && $token !== '') {
                $base = ($setting ? $setting->environment : 'sandbox') === 'production'
                    ? 'https://melhorenvio.com.br'
                    : 'https://sandbox.melhorenvio.com.br';
                $resp = Http::timeout(6)->withToken($token)->acceptJson()->get($base.'/api/v2/me');
                $status = $resp->successful() ? 'connected' : 'error_http_'.$resp->status();
            }
        } elseif ($provider === 'openai') {
            $token = $setting?->encrypted_credentials['api_key'] ?? config('services.openai.api_key');
            $baseUrl = rtrim((string) ($setting?->public_config['base_url'] ?? config('services.openai.base_url', 'https://api.openai.com/v1')), '/');
            if (is_string($token) && $token !== '') {
                $resp = Http::timeout(6)->withToken($token)->acceptJson()->get($baseUrl.'/models');
                $status = $resp->successful() ? 'connected' : 'error_http_'.$resp->status();
            }
        } elseif ($provider === 'google_search') {
            $gs = app(GoogleProductSearchService::class)->testConnection();

            return response()->json([
                'data' => [
                    'provider' => $provider,
                    'status' => $gs['status'],
                    'message' => $gs['message'],
                    'checked_at' => now()->toIso8601String(),
                ],
            ]);
        } elseif ($setting && $setting->is_active) {
            $status = 'configured';
        }

        if ($setting) {
            $setting->update(['last_healthcheck_at' => now(), 'last_healthcheck_status' => $status]);
        }

        return response()->json([
            'data' => [
                'provider' => $provider,
                'status' => $status,
                'checked_at' => now()->toIso8601String(),
            ],
        ]);
    }
}
