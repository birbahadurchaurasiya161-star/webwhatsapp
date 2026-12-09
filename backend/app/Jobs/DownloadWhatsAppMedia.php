<?php

namespace App\Jobs;

use App\Models\Message;
use App\Models\Tenant;
use App\Services\WhatsApp\ProviderRegistry;
use App\Services\WhatsApp\WhatsAppApiLogger;
use App\Services\WhatsApp\WhatsAppProviderException;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\MimeTypes;

/**
 * आई हुई media (image / video / audio / document / sticker) → Meta से download → private disk।
 * Meta का media URL कुछ मिनट का और token वाला है, इसलिए फ़ाइल अपने पास रखते हैं (sha256 जाँच provider में)।
 */
class DownloadWhatsAppMedia implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(public int $tenantId, public int $messageId) {}

    public function handle(ProviderRegistry $providers, WhatsAppApiLogger $logger, CurrentTenant $current): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if (! $tenant) {
            return;
        }

        $current->runAs($tenant, function () use ($providers, $logger): void {
            $message = Message::query()->with(['whatsappNumber' => fn ($q) => $q->withTrashed()->with('account')])->find($this->messageId);
            if (! $message || ! $message->media_id || $message->media_path || ! $message->whatsappNumber?->account?->access_token) {
                return;
            }

            try {
                $file = $logger->during('download_media', $message->whatsappNumber->whatsapp_account_id,
                    fn () => $providers->for($message->whatsappNumber)->downloadMedia($message->whatsappNumber, (string) $message->media_id));
            } catch (WhatsAppProviderException $e) {
                if ($e->isRetryable() && $this->attempts() < $this->tries) {
                    throw $e;
                }
                $this->markUnavailable($message, $e->getMessage());

                return;
            }

            if ($file->size() > config('whatsapp.media.max_inbound_bytes')) {
                $this->markUnavailable($message, 'This file is larger than the platform allows to store.');

                return;
            }

            $mime = strtolower(explode(';', $file->mimeType)[0]);
            $ext = MimeTypes::getDefault()->getExtensions($mime)[0] ?? 'bin';
            $path = "whatsapp/{$message->tenant_id}/inbound/".Str::ulid()->toBase32().'.'.$ext;
            Storage::disk(config('whatsapp.media.disk'))->put($path, $file->contents);

            $message->forceFill(['media_path' => $path, 'media_mime_type' => $mime, 'media_size' => $file->size()])->save();
        });
    }

    public function failed(\Throwable $e): void
    {
        $message = Message::withoutTenantScope()->find($this->messageId);
        if ($message && ! $message->media_path) {
            $this->markUnavailable($message, 'The file could not be downloaded from WhatsApp.');
        }
    }

    private function markUnavailable(Message $message, string $reason): void
    {
        $message->forceFill(['payload' => [...($message->payload ?? []), 'media_error' => mb_strimwidth($reason, 0, 300)]])->save();
    }
}
