<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WhatsAppMessage extends Model
{
    use HasFactory;

    public const DIRECTION_INCOMING = 'incoming';
    public const DIRECTION_OUTGOING = 'outgoing';

    public const STATUS_PENDING = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_SENT = 'sent';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_READ = 'read';
    public const STATUS_FAILED = 'failed';
    public const STATUS_RECEIVED = 'received';

    /**
     * Ordered progression for outgoing delivery statuses so out-of-order
     * webhooks do not regress a message from read -> delivered -> sent.
     */
    private const STATUS_RANK = [
        self::STATUS_PENDING => 0,
        self::STATUS_ACCEPTED => 1,
        self::STATUS_SENT => 2,
        self::STATUS_DELIVERED => 3,
        self::STATUS_READ => 4,
    ];

    protected $table = 'whatsapp_messages';

    protected $fillable = [
        'message_id',
        'recipient_phone',
        'sender_phone',
        'message_type',
        'message_content',
        'template_name',
        'template_language',
        'direction',
        'status',
        'status_updated_at',
        'error_details',
        'raw_payload',
    ];

    protected $casts = [
        'status_updated_at' => 'datetime',
        'error_details' => 'array',
        'raw_payload' => 'array',
    ];

    /**
     * Scope messages belonging to a given phone number as sender or recipient.
     */
    public function scopeForPhone(Builder $query, string $phone): Builder
    {
        return $query->where(function (Builder $q) use ($phone) {
            $q->where('sender_phone', $phone)
                ->orWhere('recipient_phone', $phone);
        });
    }

    /**
     * Check whether an incoming customer message arrived within the last 24 hours.
     */
    public static function hasActiveCustomerServiceWindow(string $phone): bool
    {
        return static::query()
            ->where('direction', self::DIRECTION_INCOMING)
            ->where('sender_phone', $phone)
            ->where('created_at', '>=', now()->subHours(24))
            ->exists();
    }

    /**
     * Apply a delivery status update while respecting status progression rules.
     */
    public function applyStatusUpdate(string $newStatus, ?array $errorDetails = null, ?\DateTimeInterface $occurredAt = null): bool
    {
        $normalized = strtolower($newStatus);

        if ($normalized === self::STATUS_FAILED) {
            $this->status = self::STATUS_FAILED;
            $this->error_details = $errorDetails;
            $this->status_updated_at = $occurredAt ?? now();

            return $this->save();
        }

        $currentRank = self::STATUS_RANK[$this->status] ?? -1;
        $nextRank = self::STATUS_RANK[$normalized] ?? null;

        if ($nextRank === null) {
            return false;
        }

        if ($nextRank < $currentRank) {
            return false;
        }

        $this->status = $normalized;
        $this->status_updated_at = $occurredAt ?? now();

        if ($errorDetails !== null) {
            $this->error_details = $errorDetails;
        }

        return $this->save();
    }
}
