<?php

namespace Tests\Feature;

use App\Models\ExternalProgramSetting;
use App\Models\NewRelease;
use App\Models\ReleaseIntakeSender;
use App\Models\ReleaseIntakeSetting;
use App\Services\ReleaseIntake\ReleaseEmailIntakeService;
use App\Services\ReleaseIntake\ReleaseSocialLinks;
use App\Services\ReleaseIntake\ReleaseTelegramDigest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReleaseSocialLinksAndTelegramTest extends TestCase
{
    use RefreshDatabase;

    public function test_html_buttons_are_detected_without_promoter_profiles_or_fake_hosts(): void
    {
        $s = app(ReleaseSocialLinks::class);
        $result = $s->extract('https://www.facebook.com/Promoter https://youtube.com.evil.test/watch?v=x', '<a href="https://www.instagram.com/sonicbeatexplosion/?utm_source=email"><img alt="Instagram"></a><a href="https://www.youtube.com/watch?v=abcdefghijk&amp;utm_source=email">Vídeo</a><a href="https://open.spotify.com/album/123">Escuchar</a><a href="https://www.facebook.com/SonicBeatExplosion">Facebook</a>', 'Sonic Beat Explosion');
        $this->assertSame('https://www.instagram.com/sonicbeatexplosion/', $result['selected']['instagram']);
        $this->assertSame('https://www.facebook.com/SonicBeatExplosion', $result['selected']['facebook']);
        $this->assertSame('https://www.youtube.com/watch?v=abcdefghijk', $result['selected']['youtube']);
        $this->assertSame('https://open.spotify.com/album/123', $result['selected']['spotify']);
        $this->assertNull($s->normalize('https://youtube.com.evil.test/watch?v=x', 'youtube'));
        $this->assertNull($s->normalize('javascript:alert(1)', 'instagram'));
        $this->assertNull($s->normalize('https://www.facebook.com/sharer/sharer.php?u=x', 'facebook'));
        $only = $s->extract('https://www.facebook.com/Promoter', '', 'Sonic Beat Explosion');
        $this->assertNull($only['selected']['facebook']);
        $this->assertNotEmpty($only['candidates']['facebook']);
        $sender = ReleaseIntakeSender::create(['email' => 'promo@example.test', 'entity_name' => 'Agency', 'entity_type' => 'agency', 'is_active' => true]);
        $result = app(ReleaseEmailIntakeService::class)->ingestAuthorizedMessage(['message_id' => 'social-test@example.test', 'sender_email' => $sender->email, 'subject' => 'Sonic Beat Explosion-Chasing Ghosts-6th November 2026', 'body_text' => 'Nuevo album', 'body_html' => '<a href="https://www.instagram.com/sonicbeatexplosion/">Instagram</a>', 'raw_headers' => "Authentication-Results: mx.google.com; spf=pass; dkim=pass header.d=example.test; dmarc=pass\r\n", 'received_at' => now()], $sender);
        $this->assertSame('https://www.instagram.com/sonicbeatexplosion/', $result['release']->instagram_url);
        $this->assertFalse($result['release']->is_active);
        $this->assertNull($result['release']->audio_path);
        config(['view.compiled' => sys_get_temp_dir().'/sevenrock-view-cache']);
        $form = view('admin.new-releases._form', ['newRelease' => $result['release'], 'radioArtists' => collect(), 'errors' => new ViewErrorBag])->render();
        $this->assertStringContainsString('name="facebook_url"', $form);
        $this->assertStringContainsString('name="instagram_url"', $form);

    }

    public function test_pending_and_published_summaries_retry_and_do_not_duplicate_or_publish(): void
    {
        ReleaseIntakeSetting::setValue('telegram_enabled', '1');
        ReleaseIntakeSetting::setValue('telegram_since', now()->subMinute()->toDateTimeString());
        ExternalProgramSetting::setValue('telegram_chat_id', '123');
        config(['services.external_programs.telegram_bot_token' => 'test-only']);
        $r = NewRelease::withoutEvents(fn () => NewRelease::create(['title' => 'Chasing Ghosts', 'artist_name' => 'Sonic Beat Explosion', 'slug' => 'sbe-test', 'origin' => 'email', 'is_active' => false, 'review_status' => 'pending_review', 'facebook_url' => 'https://www.facebook.com/SonicBeatExplosion']));
        Http::fakeSequence()->push(['ok' => false], 429)->push(['ok' => true, 'result' => ['message_id' => 1]], 200)->push(['ok' => true, 'result' => ['message_id' => 2]], 200);
        $d = app(ReleaseTelegramDigest::class);
        $this->assertSame(0, $d->send()['sent']);
        $event = DB::table('release_telegram_events')->first();
        $this->assertNull($event->notified_at);
        $this->assertSame(1, $event->attempts);
        $this->assertFalse($r->fresh()->is_active);
        $this->travel(6)->minutes();
        $this->assertSame(1, $d->send()['sent']);
        $this->assertSame(0, $d->send()['sent']);
        Http::assertSentCount(2);
        NewRelease::withoutEvents(fn () => $r->forceFill(['is_active' => true, 'review_status' => 'published', 'security_status' => 'passed', 'published_at' => now()])->save());
        $this->assertSame(1, $d->send()['sent']);
        $this->assertSame(0, $d->send()['sent']);
        Http::assertSentCount(3);
        $this->assertSame(2, DB::table('release_telegram_events')->count());
    }

    public function test_failure_summary_and_public_social_links_escape_unsafe_urls(): void
    {
        ReleaseIntakeSetting::setValue('telegram_enabled', '1');
        $r = NewRelease::withoutEvents(fn () => NewRelease::create(['title' => 'Test', 'artist_name' => 'Artist', 'slug' => 'test', 'origin' => 'email', 'review_status' => 'pending_review', 'is_active' => false, 'facebook_url' => 'javascript:alert(1)', 'instagram_url' => 'https://www.instagram.com/artist']));
        app(ReleaseTelegramDigest::class)->failure($r, ValidationException::withMessages(['cover' => 'Falta portada acreditada']));
        $p = json_decode(DB::table('release_telegram_events')->first()->payload, true);
        $this->assertStringContainsString('Falta portada', $p['error']);
        $this->assertFalse($r->fresh()->is_active);
        config(['view.compiled' => sys_get_temp_dir().'/sevenrock-view-cache']);
        $html = view('components.release-social-links', ['release' => $r])->render();
        $this->assertStringContainsString('https://www.instagram.com/artist',$html);
        $this->assertStringNotContainsString('javascript:',$html);
    }
}
