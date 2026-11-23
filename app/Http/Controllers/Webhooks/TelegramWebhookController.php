<?php

namespace App\Http\Controllers\Webhooks;

use App\Domain\Telegram\Jobs\ProcessTelegramUpdate;
use App\Domain\Telegram\Models\TelegramBot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TelegramWebhookController
{
    public function __invoke(Request $request, string $botPublicId): JsonResponse
    {
        $bot = TelegramBot::where('public_id', $botPublicId)->where('is_active', true)->first();

        // Telegram echoes the secret given to setWebhook in this header; without it anyone could post updates.
        $secret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
        if (! $bot || $secret === '' || ! hash_equals($bot->webhook_secret, $secret)) {
            return response()->json(['error' => ['code' => 'telegram.unauthorized']], 401);
        }

        $updateId = $request->input('update_id');
        if (! is_int($updateId)) {
            return response()->json(['ok' => true]); // not an update we understand; acknowledge so Telegram stops retrying
        }

        // Telegram redelivers until it gets a 2xx, so each update_id is processed once per bot.
        $fresh = DB::table('telegram_updates')->insertOrIgnore([
            'telegram_bot_id' => $bot->id, 'update_id' => $updateId, 'received_at' => now(),
        ]);
        if ($fresh) {
            ProcessTelegramUpdate::dispatch($bot->id, $request->only(['update_id', 'message', 'callback_query']));
        }

        return response()->json(['ok' => true]);
    }
}
