<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Models\MarketingIntegration;
use Illuminate\Support\Facades\Http;

class InstagramPublishingService
{
    public const SUPPORTED_FORMATS = ['FEED_IMAGE', 'CAROUSEL', 'REELS', 'STORY'];

    public function __construct(
        private readonly GoogleMerchantFeedService $merchantFeed,
    ) {}

    /**
     * Verifica o status real da conta Instagram Business vinculada via Graph API.
     *
     * @return array<string, mixed>
     */
    public function inspectConnection(): array
    {
        $integration = MarketingIntegration::query()->where('platform', 'instagram_graph')->first();
        if (! $integration) {
            return [
                'connected' => false,
                'status' => 'not_configured',
                'supported_formats' => self::SUPPORTED_FORMATS,
                'message' => 'Integração Instagram Graph API ainda não inicializada.',
                'missing_fields' => ['account_id', 'access_token'],
            ];
        }

        $igUserId = trim((string) ($integration->account_id ?? ''));
        $creds = $this->merchantFeed->decryptCredentials($integration->encrypted_credentials);
        $accessToken = trim((string) ($creds['access_token'] ?? ''));

        if ($igUserId === '' || $accessToken === '') {
            return [
                'connected' => false,
                'status' => 'not_configured',
                'supported_formats' => self::SUPPORTED_FORMATS,
                'account_id' => $igUserId !== '' ? $igUserId : null,
                'message' => 'Informe o ID da conta Instagram Business e o Access Token com permissão instagram_content_publish.',
                'missing_fields' => array_values(array_filter([
                    $igUserId === '' ? 'account_id' : null,
                    $accessToken === '' ? 'access_token' : null,
                ])),
            ];
        }

        try {
            $res = Http::timeout(10)
                ->acceptJson()
                ->get("https://graph.facebook.com/v21.0/{$igUserId}", [
                    'fields' => 'id,username,name,followers_count,media_count',
                    'access_token' => $accessToken,
                ]);

            if (! $res->successful()) {
                $err = (string) ($res->json('error.message') ?? 'HTTP ' . $res->status());

                return [
                    'connected' => false,
                    'status' => 'error',
                    'supported_formats' => self::SUPPORTED_FORMATS,
                    'account_id' => $igUserId,
                    'message' => "Instagram Graph API recusou a consulta: {$err}",
                    'missing_fields' => [],
                ];
            }

            return [
                'connected' => true,
                'status' => 'connected',
                'supported_formats' => self::SUPPORTED_FORMATS,
                'account_id' => (string) $res->json('id', $igUserId),
                'username' => $res->json('username'),
                'name' => $res->json('name'),
                'followers_count' => $res->json('followers_count'),
                'message' => 'Conta Instagram Business conectada via Graph API.',
                'missing_fields' => [],
            ];
        } catch (\Throwable $e) {
            return [
                'connected' => false,
                'status' => 'error',
                'supported_formats' => self::SUPPORTED_FORMATS,
                'account_id' => $igUserId,
                'message' => 'Falha ao consultar Instagram Graph API: ' . $e->getMessage(),
                'missing_fields' => [],
            ];
        }
    }

    /**
     * Publica mídia única (Feed ou Story) na conta Instagram Business via Graph API oficial.
     * Exige URL pública da imagem e instrução explícita.
     *
     * @return array<string, mixed>
     */
    public function publishSingleMedia(string $imageUrl, string $caption, string $format = 'FEED_IMAGE'): array
    {
        $status = $this->inspectConnection();
        if (! $status['connected']) {
            return [
                'published' => false,
                'status' => $status['status'],
                'message' => $status['message'],
            ];
        }

        $integration = MarketingIntegration::query()->where('platform', 'instagram_graph')->firstOrFail();
        $igUserId = trim((string) $integration->account_id);
        $creds = $this->merchantFeed->decryptCredentials($integration->encrypted_credentials);
        $accessToken = trim((string) $creds['access_token']);

        $containerPayload = [
            'image_url' => $imageUrl,
            'access_token' => $accessToken,
        ];
        if (strtoupper($format) === 'STORY') {
            $containerPayload['media_type'] = 'STORIES';
        } else {
            $containerPayload['caption'] = $caption;
        }

        $containerRes = Http::timeout(15)
            ->asForm()
            ->post("https://graph.facebook.com/v21.0/{$igUserId}/media", $containerPayload);

        if (! $containerRes->successful() || ! $containerRes->json('id')) {
            return [
                'published' => false,
                'status' => 'error',
                'message' => (string) ($containerRes->json('error.message') ?? 'Falha ao criar container de mídia no Instagram.'),
            ];
        }

        $creationId = (string) $containerRes->json('id');
        $publishRes = Http::timeout(15)
            ->asForm()
            ->post("https://graph.facebook.com/v21.0/{$igUserId}/media_publish", [
                'creation_id' => $creationId,
                'access_token' => $accessToken,
            ]);

        if (! $publishRes->successful() || ! $publishRes->json('id')) {
            return [
                'published' => false,
                'status' => 'error',
                'creation_id' => $creationId,
                'message' => (string) ($publishRes->json('error.message') ?? 'Falha ao publicar container no Instagram.'),
            ];
        }

        return [
            'published' => true,
            'status' => 'published',
            'media_id' => (string) $publishRes->json('id'),
            'creation_id' => $creationId,
            'format' => strtoupper($format),
        ];
    }
}
