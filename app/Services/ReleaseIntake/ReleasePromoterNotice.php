<?php

namespace App\Services\ReleaseIntake;

use App\Mail\NewReleasePublishedMail;
use App\Models\NewRelease;
use App\Models\ReleaseIntakeSender;
use App\Models\ReleaseIntakeSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class ReleasePromoterNotice
{
    public function recipientFor(NewRelease $release): ?string
    {
        $email = strtolower(trim((string) $release->source_sender_email));
        $auth = $release->source_sender_auth ?? [];
        if ($release->origin !== 'email' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || ! ($auth['is_authenticated'] ?? false) || ($auth['is_spoofing'] ?? true) || ($auth['status'] ?? '') !== 'verified') {
            return null;
        }

        return ReleaseIntakeSender::whereRaw('LOWER(email) = ?', [$email])->where('is_active', true)->exists() ? $email : null;
    }

    public function enabled(): bool
    {
        return filter_var(ReleaseIntakeSetting::getValue('promoter_email_enabled', '0'), FILTER_VALIDATE_BOOLEAN);
    }

    public function capture(NewRelease $release): bool
    {
        $recipient = $this->recipientFor($release);
        if (! $this->enabled() || ! $recipient || ! $release->isPubliclyAccessible()) {
            return false;
        }
        $payload = ['recipient' => $recipient, 'from' => config('mail.from.address'), 'public_url' => $release->url, 'status' => 'pending'];

        return DB::table('release_telegram_events')->insertOrIgnore(['new_release_id' => $release->id, 'event' => 'promoter_email', 'fingerprint' => hash('sha256', 'release-promoter-publication:'.$release->id), 'payload' => json_encode($payload), 'created_at' => now(), 'updated_at' => now()]) === 1;
    }

    public function send(): array
    {
        if (! $this->enabled()) {
            return ['accepted' => 0, 'reason' => 'disabled'];
        }
        $since = ReleaseIntakeSetting::getValue('promoter_email_since');
        if ($since) {
            NewRelease::where('origin', 'email')->where('published_at', '>=', $since)->chunkById(100, function ($rows) {
                foreach ($rows as $r) {
                    $this->capture($r);
                }
            });
        }
        $events = DB::table('release_telegram_events')->where('event', 'promoter_email')->whereNull('notified_at')->where('payload->status', 'pending')
            ->whereExists(function ($q) {
                $q->selectRaw('1')->from('new_releases')->whereColumn('new_releases.id', 'release_telegram_events.new_release_id')->whereNull('new_releases.deleted_at')->where('new_releases.is_active', true);
            })
            ->orderBy('id')->limit(20)->get();
        $accepted = 0;
        $review = DB::table('release_telegram_events')->where('event', 'promoter_email')->whereIn('payload->status', ['requires_review', 'sending'])->count();
        foreach ($events as $e) {
            $p = json_decode($e->payload, true);
            if (($p['status'] ?? '') !== 'pending') {
                $review++;

                continue;
            }
            $r = NewRelease::find($e->new_release_id);
            if (! $r || ! $r->isPubliclyAccessible()) {
                continue;
            }
            if ($this->recipientFor($r) !== $p['recipient']) {
                $p['status'] = 'requires_review';
                DB::table('release_telegram_events')->where('id', $e->id)->update(['payload' => json_encode($p), 'last_error' => 'El destinatario ya no coincide con el remitente autenticado; revisar.']);
                $review++;

                continue;
            }
            // Persist before SMTP. An interrupted or ambiguous delivery is never retried automatically.
            $p['status'] = 'sending';
            DB::table('release_telegram_events')->where('id', $e->id)->update(['payload' => json_encode($p), 'attempts' => $e->attempts + 1, 'updated_at' => now()]);
            try {
                $message = new NewReleasePublishedMail($r);
                $result = Mail::to($p['recipient'])->send($message);
                $smtp = config('mail.mailers.'.config('mail.default').'.transport') === 'smtp';
                $p['status'] = $smtp ? 'accepted_smtp' : 'accepted_transport';
                $p['message_id'] = $result?->getMessageId();
                $p['accepted_at'] = now()->toIso8601String();
                DB::table('release_telegram_events')->where('id', $e->id)->update(['payload' => json_encode($p), 'notified_at' => now(), 'last_error' => null, 'updated_at' => now()]);
                $accepted++;
            } catch (\Throwable $error) {
                $p['status'] = 'requires_review';
                DB::table('release_telegram_events')->where('id', $e->id)->update(['payload' => json_encode($p), 'last_error' => 'Envío no confirmado; revisar antes de repetir para evitar duplicados.', 'updated_at' => now()]);
                $review++;
            }
        }

        return ['accepted' => $accepted, 'requires_review' => $review];
    }

    public function statusFor(NewRelease $release): ?array
    {
        $row = DB::table('release_telegram_events')->where('new_release_id', $release->id)->where('event', 'promoter_email')->first();

        return $row ? array_merge(json_decode($row->payload, true), ['last_error' => $row->last_error]) : null;
    }
}
