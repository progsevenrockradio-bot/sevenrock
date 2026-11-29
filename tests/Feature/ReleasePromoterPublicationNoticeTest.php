<?php

namespace Tests\Feature;

use App\Mail\NewReleasePublishedMail;
use App\Mail\ReleaseProposalsPreviewMail;
use App\Models\NewRelease;
use App\Models\ReleaseIntakeSender;
use App\Models\ReleaseIntakeSetting;
use App\Services\ReleaseIntake\ReleasePromoterNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ReleasePromoterPublicationNoticeTest extends TestCase
{
    use RefreshDatabase;

    private function release(): NewRelease
    {
        ReleaseIntakeSender::create(['email' => 'promoter@example.test', 'entity_name' => 'Promoter', 'entity_type' => 'agency', 'is_active' => true]);
        ReleaseIntakeSetting::setValue('promoter_email_enabled', '1');
        ReleaseIntakeSetting::setValue('promoter_email_since', now()->subMinute()->toDateTimeString());

        return NewRelease::withoutEvents(fn () => NewRelease::create(['title' => 'Single', 'artist_name' => 'Band', 'slug' => 'band-single', 'origin' => 'email', 'author_email' => 'wrong@example.test', 'source_sender_email' => 'promoter@example.test', 'source_sender_auth' => ['status' => 'verified', 'is_authenticated' => true, 'is_spoofing' => false], 'is_active' => false, 'review_status' => 'pending_review']));
    }

    public function test_only_original_authenticated_promoter_is_notified_once_after_publication(): void
    {
        Mail::fake();
        $r = $this->release();
        $s = app(ReleasePromoterNotice::class);
        $this->assertSame('promoter@example.test', $s->recipientFor($r));
        $this->assertFalse($s->capture($r));
        $this->assertSame(0, $s->send()['accepted']);
        Mail::assertNothingSent();
        NewRelease::withoutEvents(fn () => $r->forceFill(['is_active' => true, 'review_status' => 'published', 'security_status' => 'passed', 'published_at' => now()])->save());
        $this->assertSame(1, $s->send()['accepted']);
        $this->assertSame(0, $s->send()['accepted']);
        Mail::assertSent(NewReleasePublishedMail::class, fn ($mail) => $mail->hasTo('promoter@example.test') && ! $mail->hasTo('wrong@example.test') && $mail->newRelease->url === $r->url);
        Mail::assertSentCount(1);
        $payload = json_decode(DB::table('release_telegram_events')->where('event', 'promoter_email')->first()->payload, true);
        $this->assertSame('promoter@example.test', $payload['recipient']);
        $this->assertSame($r->url, $payload['public_url']);
    }

    public function test_unverified_or_unconfirmed_send_never_resends_automatically(): void
    {
        $r = $this->release();
        $s = app(ReleasePromoterNotice::class);
        $r->source_sender_auth = ['status' => 'spoofing', 'is_authenticated' => false, 'is_spoofing' => true];
        $this->assertNull($s->recipientFor($r));
        $r->refresh();
        NewRelease::withoutEvents(fn () => $r->forceFill(['is_active' => true, 'review_status' => 'published', 'security_status' => 'passed', 'published_at' => now()])->save());
        Mail::shouldReceive('to')->once()->with('promoter@example.test')->andThrow(new \RuntimeException('SMTP connection interrupted'));
        $this->assertSame(1, $s->send()['requires_review']);
        $this->assertSame(1, $s->send()['requires_review']);
        $event = DB::table('release_telegram_events')->where('event', 'promoter_email')->first();
        $this->assertSame(1, $event->attempts);
        $this->assertNull($event->notified_at);
        $this->assertSame('requires_review', json_decode($event->payload, true)['status']);
    }

    public function test_preview_is_labelled_unpublished_and_channels_are_not_embedded_as_videos(): void
    {
        $r = $this->release();
        config(['view.compiled' => sys_get_temp_dir().'/sevenrock-view-cache']);
        $mail = new ReleaseProposalsPreviewMail(collect([$r]));
        $html = $mail->render();
        $this->assertStringContainsString('Todavía no están publicadas', $html);
        $this->assertStringContainsString('Single', $html);
        $r->youtube_url = 'https://www.youtube.com/@theband';
        $this->assertSame('', $r->youtube_embed_url);
        $r->youtube_url = 'https://www.youtube.com/watch?v=abcdefghijk';
        $this->assertStringContainsString('/embed/abcdefghijk', $r->youtube_embed_url);
        $this->get(route('admin.new-releases.publication-notice',$r))->assertRedirect();
    }
}
