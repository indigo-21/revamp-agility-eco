<?php

namespace App\Http\Controllers;

use App\Models\TempSyncLogs;
use App\Models\User;
use App\Services\Sync\NotReady;
use App\Services\Sync\StatementParser;
use App\Services\Sync\SyncApplier;
use App\Services\Sync\UnsupportedStatement;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The installed app sends each change as the SQL it ran locally, and deletes
 * its copy on any 2xx. The text is read, never run.
 */
class TempSyncLogsController extends Controller
{
    public function storeQuery(Request $request): JsonResponse
    {
        $query = trim($request->validate(['query' => ['required', 'string', 'max:65535']])['query']);
        $user = $request->user();

        abort_unless($user->propertyInspector, 403);

        try {
            return Cache::lock("sync:{$user->id}", 30)
                ->block(config('sync.lock_wait_seconds'), fn () => $this->receive($query, $user, $request->ip()));
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Still saving your last change, try again.'], 503);
        }
    }

    private function receive(string $query, User $user, ?string $ip): JsonResponse
    {
        $record = ['user_id' => $user->id, 'hash' => hash('sha256', $query)];

        $seen = TempSyncLogs::where($record)
            ->where('created_at', '>=', now()->subHours(config('sync.repeat_window_hours')))
            ->exists();

        if ($seen) {
            return response()->json(['message' => 'Query already stored']);
        }

        try {
            DB::transaction(function () use ($query, $user, $record) {
                (new SyncApplier)->apply((new StatementParser)->parse($query), $user);
                TempSyncLogs::create($record + ['status' => 'applied', 'sql_query' => '']);
            }, 3);
        } catch (UnsupportedStatement $e) {
            $this->hold($record, $query, $e->getMessage(), $ip);
        } catch (NotReady $e) {
            // If what it belongs to is held, waiting would never end.
            if (! $this->isHeld($user, $e->parentId)) {
                return response()->json(['message' => $e->getMessage()], 503);
            }

            $this->hold($record, $query, 'belongs to a held change', $ip);
        } catch (QueryException $e) {
            // Its message holds the values, so only the codes are logged.
            Log::error('Sync write failed', ['user_id' => $user->id, 'code' => $e->getCode()]);

            return response()->json(['message' => 'Could not save the change.'], 500);
        }

        return response()->json(['message' => 'Query stored successfully']);
    }

    private function hold(array $record, string $query, string $reason, ?string $ip): void
    {
        $held = TempSyncLogs::create($record + ['status' => 'held', 'reason' => $reason, 'sql_query' => $query]);

        Log::channel('security')->warning('Sync change held', [
            'user_id' => $record['user_id'], 'log_id' => $held->id, 'reason' => $reason, 'ip' => $ip,
        ]);
    }

    private function isHeld(User $user, string $parentId): bool
    {
        return Str::isUuid($parentId) && TempSyncLogs::where('user_id', $user->id)
            ->where('status', 'held')
            ->where('sql_query', 'like', "%{$parentId}%")
            ->exists();
    }
}
