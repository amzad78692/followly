<?php

namespace App\Models;

use App\Enums\ReportReason;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A user's report of a profile or a collection (Google Play's User Generated Content policy).
 * Admins review them under Moderation → Reports: they hide the collection, clear the bio or
 * photos, suspend the account, or dismiss the report.
 */
class Report extends Model
{
    public const PENDING = 'pending';

    public const RESOLVED = 'resolved';

    public const DISMISSED = 'dismissed';

    protected $fillable = [
        'reporter_id',
        'reportable_type',
        'reportable_id',
        'reason',
        'details',
        'status',
        'resolution',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $attributes = [
        'status' => self::PENDING,
    ];

    protected function casts(): array
    {
        return [
            'reason' => ReportReason::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by');
    }

    /** The reported User or Collection; null once it has been deleted. */
    public function reportable(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopePending(Builder $query): void
    {
        $query->where('status', self::PENDING);
    }

    /**
     * The user behind the reported content: the reported user, or the collection's owner.
     */
    public function reportedUser(): ?User
    {
        return match (true) {
            $this->reportable instanceof User => $this->reportable,
            $this->reportable instanceof Collection => $this->reportable->user,
            default => null,
        };
    }

    /** What was reported, for the admin list. */
    public function subjectLabel(): string
    {
        return match (true) {
            $this->reportable instanceof User => "@{$this->reportable->username} ({$this->reportable->name})",
            $this->reportable instanceof Collection => "“{$this->reportable->name}” by {$this->reportable->user?->name}",
            default => 'Deleted',
        };
    }

    /**
     * Close this report and every other pending report of the same profile or collection, so
     * one action answers them all.
     */
    public function close(string $status, string $resolution, ?Admin $admin = null): void
    {
        static::pending()
            ->where('reportable_type', $this->reportable_type)
            ->where('reportable_id', $this->reportable_id)
            ->update([
                'status' => $status,
                'resolution' => $resolution,
                'reviewed_by' => $admin?->id,
                'reviewed_at' => now(),
            ]);

        $this->refresh();
    }

    public function resolve(string $resolution, ?Admin $admin = null): void
    {
        $this->close(self::RESOLVED, $resolution, $admin);
    }

    public function dismiss(?Admin $admin = null): void
    {
        $this->close(self::DISMISSED, 'No action needed', $admin);
    }
}
