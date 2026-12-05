<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExternalNewsNotification extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_SENT_TEST = 'sent_test';
    public const STATUS_SKIPPED_INVALID_RECIPIENT = 'skipped_invalid_recipient';
    public const STATUS_SKIPPED_INVALID_TEST_RECIPIENT = 'skipped_invalid_test_recipient';
    public const STATUS_SKIPPED_UNVERIFIED_REPLY_TO = 'skipped_unverified_reply_to';
    public const STATUS_SKIPPED_DISABLED = 'skipped_disabled';
    public const STATUS_REQUIRES_REVIEW = 'requires_review';
    public const STATUS_FAILED = 'failed';

    protected $table = 'external_news_notifications';

    protected $fillable = [
        'publishable_type',
        'publishable_id',
        'recipient_email',
        'recipient_type',
        'contact_name',
        'band_name',
        'public_url',
        'status',
        'promo_invite_included',
        'failure_reason',
        'message_id',
        'sent_at',
        'attempts',
    ];

    protected function casts(): array
    {
        return [
            'promo_invite_included' => 'boolean',
            'sent_at'               => 'datetime',
            'attempts'              => 'integer',
        ];
    }
}

