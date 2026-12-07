<?php

namespace App\Services;

use App\Models\{PressSubmission, Post, NewRelease};
use Illuminate\Support\Facades\{Cache, Http, Mail, URL};

class PressSubmissionNotifications
{
    public function process(PressSubmission $submission): string
    {
        if (! config('press_submissions.notifications_enabled')) return 'disabled';
        return Cache::lock('press-mail:'.$submission->id, 120)->block(2, function () use ($submission): string {
            $s = $submission->fresh();
            // Ambiguous SMTP outcomes require review, never a blind resend.
            if (in_array($s->mail_state, ['sending', 'requires_review'], true)) return 'requires_review';
            $p = $s->payload;
            if (! filter_var($p['email'] ?? '', FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $p['email'])) return 'invalid_recipient';
            if (! $s->verification_sent_at) {
                $link = URL::temporarySignedRoute('press-submissions.verify', now()->addDays(3), ['submission' => $s->id]);
                return $this->send($s, $p['email'], 'Confirma tu envío a Seven Rock Radio',
                    'Hola '.$p['contact_name'].",\n\nHemos recibido tu material con referencia ".$s->id.".\nConfirma tu correo para que podamos avisarte si se publica:\n".$link."\n\nEl envío está pendiente de revisión y no garantiza publicación ni emisión.", 'verification_sent_at');
            }
            if (! $s->email_verified_at || $s->publication_notified_at) return 'waiting_or_already_notified';
            if (! empty($p['embargo'])) {
                // Free-text embargo cannot be interpreted safely: editor must confirm it has been resolved.
                if ($s->status !== 'embargo_cleared') return 'embargo_requires_review';
            }
            $target = $s->target;
            $url = null;
            if ($target instanceof NewRelease && $target->isPubliclyAccessible()) {
                $url = $target->url;
            } elseif ($target instanceof Post && Post::published()->whereKey($target->id)->exists()
                && (! $target->published_at || $target->published_at->isPast())) {
                $url = $target->url !== '#' ? $target->url : null;
            }
            if (! $url) return 'not_published';
            try {
                // Canonical application route only; no sender-supplied link is requested here.
                if (! Http::connectTimeout(2)->timeout(5)->withoutRedirecting()->get($url)->successful()) return 'public_link_pending';
            } catch (\Throwable) { return 'public_link_pending'; }
            return $this->send($s, $p['email'], 'Tu publicación en Seven Rock Radio',
                'Hola '.$p['contact_name'].",\n\nTu publicación ya está disponible en Seven Rock Radio:\n".$url."\n\nGracias por compartir tu material con nosotros.\nEquipo de Seven Rock Radio", 'publication_notified_at');
        });
    }

    private function send(PressSubmission $s, string $recipient, string $subject, string $text, string $timestamp): string
    {
        $s->update(['mail_state' => 'sending', 'mail_attempted_at' => now()]);
        try {
            Mail::to($recipient)->send(new \App\Mail\PressSubmissionNotice($subject, $text));
        } catch (\Throwable) {
            $s->update(['mail_state' => 'requires_review']);
            return 'requires_review';
        }
        $s->update([$timestamp => now(), 'mail_state' => 'sent']);
        return 'sent';
    }
}
