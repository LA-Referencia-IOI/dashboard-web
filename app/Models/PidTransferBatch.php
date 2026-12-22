<?php

namespace App\Models;

use App\Services\AdminAuthorityApi;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PidTransferBatch extends Model
{
    protected $fillable = ['user_id', 'source_authority_id', 'target_authority_id', 'reason', 'arks', 'receipts', 'token'];
    protected $casts = ['arks' => 'array', 'receipts' => 'array', 'busy_until' => 'datetime'];

    public static function current(int $admin, string $source): ?self
    {
        return self::where('user_id', $admin)->where('source_authority_id', $source)->where('open', true)->first();
    }

    public function busy(): bool
    {
        return $this->busy_until && $this->busy_until->isFuture();
    }

    public function complete(): bool
    {
        return count($this->receipts) === count($this->arks);
    }

    // Consume each page token once. A stale tab must never advance a different PID
    // or overwrite a newer result, even if a slow request outlives its lease.
    private function advance(string $token, array $changes): void
    {
        abort_unless($this->token === $token, 409);
        $this->forceFill($changes + ['token' => (string) Str::uuid()]);
        $updated = self::whereKey($this->id)->where('open', true)->where('token', $token)
            ->update($this->getDirty());
        abort_unless($updated === 1, 409);
        $this->syncOriginal();
    }

    public function close(string $token): void
    {
        abort_if($this->busy(), 409);
        $this->advance($token, ['open' => null]);
    }

    public function transferNext(string $token, AdminAuthorityApi $api): array
    {
        abort_if($this->busy() || $this->complete(), 409);
        $receipts = $this->receipts;
        $ark = $this->arks[count($receipts)];

        // Commit before HTTP. A killed PHP process leaves a visible uncertainty,
        // with a bounded wait longer than Admin's 180-second request timeout.
        $this->advance($token, [
            'busy_until' => now()->addSeconds(210),
            'warning' => 'No result recorded. Check ownership and pending transactions before resuming.',
        ]);
        $outcome = $api->transferOwner([
            'ark' => $ark,
            'source_authority_id' => $this->source_authority_id,
            'target_authority_id' => $this->target_authority_id,
            'reason' => $this->reason,
        ]);
        if ($outcome['status'] !== 'unconfirmed') {
            $receipts[] = $outcome;
        }
        $this->advance($this->token, [
            'busy_until' => null,
            'warning' => $outcome['message'] ?? null,
            'receipts' => $receipts,
        ]);

        return $outcome + ['ark' => $ark, 'token' => $this->token];
    }
}
