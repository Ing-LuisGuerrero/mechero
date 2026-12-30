<?php

namespace App\Models;

use App\Exceptions\TerminalRevocationRequired;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $branch_id
 * @property string $name
 * @property CarbonImmutable $authorized_at
 * @property CarbonImmutable|null $revoked_at
 * @property string|null $credential_hash
 * @property string|null $browser_hash
 * @property string|null $generation
 * @property string|null $screen_version
 */
#[Hidden(['credential_hash', 'browser_hash', 'generation', 'screen_version'])]
class ServiceTerminal extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['authorized_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }

    public function expiresAt(): CarbonImmutable
    {
        return $this->authorized_at->addDays(30);
    }

    public function status(CarbonImmutable $now): string
    {
        if ($this->revoked_at !== null) {
            return 'revoked';
        }

        return $now->gte($this->expiresAt()) ? 'expired' : 'authorized';
    }

    public function visibleAt(CarbonImmutable $now): bool
    {
        return ($this->revoked_at ?? $this->expiresAt())->addDays(30)->gt($now);
    }

    public function ensureCanLeaveMode(CarbonImmutable $now): void
    {
        if ($this->status($now) === 'authorized') {
            throw new TerminalRevocationRequired('Revoke the terminal in Dashboard first.');
        }
    }

    public function revoke(CarbonImmutable $now): void
    {
        if ($this->status($now) !== 'authorized') {
            return;
        }

        $this->revoked_at = $now;
        $this->credential_hash = null;
        $this->browser_hash = null;
        $this->save();
        $this->endEmployeeSession();
    }

    public function endEmployeeSession(): void
    {
        if ($this->screen_version !== null) {
            DB::table('service_approvals')->where('pending_session', hash('sha256', $this->screen_version))->delete();
        }
        DB::table('terminal_employee_sessions')->where('terminal_id', $this->id)->delete();
    }
}
