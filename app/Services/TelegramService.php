<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramService
{
    private string $token;

    private string $apiUrl;

    public function __construct()
    {
        $this->token = (string) config('services.telegram.token');
        $this->apiUrl = rtrim((string) config('services.telegram.api_url', 'https://api.telegram.org/bot'), '/');
    }

    /**
     * Send a plain-text message to a single Telegram chat.
     */
    public function sendMessage(int|string $chatId, string $text): bool
    {
        if (config('staging.enabled') && ! config('staging.integrations.telegram')) {
            Log::warning('Telegram delivery skipped because it is disabled in staging.');

            return false;
        }

        try {
            $response = Http::post("{$this->apiUrl}{$this->token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $text,
            ]);

            if (! $response->successful()) {
                Log::channel('telegram')->error('Telegram sendMessage failed', [
                    'chat_id' => $chatId,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return false;
            }

            return true;
        } catch (ConnectionException $e) {
            Log::channel('telegram')->error('Telegram sendMessage connection error', [
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Send a message to all users that have a telegram_chat_id configured.
     */
    public function sendToAllRecipients(string $text): void
    {
        $chatIds = $this->recipientQuery()->pluck('telegram_chat_id');

        if ($chatIds->isEmpty()) {
            Log::channel('telegram')->warning('sendToAllRecipients: no recipients configured');

            return;
        }

        foreach ($chatIds as $chatId) {
            $this->sendMessage($chatId, $text);
        }
    }

    public function countRecipients(): int
    {
        return $this->recipientQuery()->count();
    }

    /** @return Builder<User> */
    private function recipientQuery(): Builder
    {
        return User::query()
            ->whereNotNull('telegram_chat_id')
            ->where('telegram_notifications_enabled', true);
    }
}
