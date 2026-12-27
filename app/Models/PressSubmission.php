<?php

namespace App\Models;

use Illuminate\Database\Eloquent\{Builder, Model};
use Illuminate\Database\Eloquent\Relations\MorphTo;

class PressSubmission extends Model
{
    public const TEST_FIXTURE_DISK = 'test_fixture';
    public const TEST_FIXTURE_PREFIX = 'test-fixture/';

    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $hidden = ['payload', 'files', 'fingerprint', 'storage_prefix'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array', 'files' => 'array',
            'is_test_fixture' => 'boolean',
            'email_verified_at' => 'datetime', 'verification_sent_at' => 'datetime',
            'publication_notified_at' => 'datetime', 'mail_attempted_at' => 'datetime',
        ];
    }

    public function scopeReal(Builder $query): Builder
    {
        return $query->where('is_test_fixture', false)
            ->where('storage_disk', '!=', self::TEST_FIXTURE_DISK);
    }

    public function scopeTestFixtures(Builder $query): Builder
    {
        return $query->where('is_test_fixture', true)
            ->where('storage_disk', self::TEST_FIXTURE_DISK);
    }

    public function isTestFixture(): bool
    {
        $payload = is_array($this->payload) ? $this->payload : [];

        return (bool) $this->is_test_fixture === true
            && $this->storage_disk === self::TEST_FIXTURE_DISK
            && str_starts_with((string) $this->storage_prefix, self::TEST_FIXTURE_PREFIX)
            && ($payload['_test_fixture'] ?? false) === true;
    }

    public function isExcludedFromLiveNotifications(): bool
    {
        $payload = is_array($this->payload) ? $this->payload : [];

        return (bool) $this->is_test_fixture
            || $this->storage_disk === self::TEST_FIXTURE_DISK
            || str_starts_with((string) $this->storage_prefix, self::TEST_FIXTURE_PREFIX)
            || ! empty($payload['_test_fixture']);
    }

    public function target(): MorphTo { return $this->morphTo(); }
}
