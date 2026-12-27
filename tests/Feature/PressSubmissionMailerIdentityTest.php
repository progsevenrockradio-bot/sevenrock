<?php
namespace Tests\Feature;
use App\Models\Post;
use App\Services\PressSubmissionNotifications;
use App\Mail\PressSubmissionNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;
class PressSubmissionMailerIdentityTest extends TestCase
{
    use RefreshDatabase;
    private function fixture() {
        $post=Post::withoutEvents(fn()=>Post::create(['title'=>'Transport test','slug'=>'transport-test','author'=>'Seven Rock Radio','content'=>'Test','status'=>'draft','is_published'=>false]));
        return app(PressSubmissionNotifications::class)->createTestFixture($post);
    }
    public function test_press_mail_uses_dedicated_identity_without_changing_robot(): void {
        Mail::fake();
        config(['cache.default'=>'array','mail.default'=>'smtp','mail.mailers.smtp.username'=>Post::DARTH_VADER_EMAIL,
          'press_submissions.mailer'=>'press_notices','press_submissions.from_address'=>PressSubmissionNotifications::PRESS_SENDER,
          'press_submissions.notifications_test_recipient'=>null,
          'press_submissions.smtp'=>['host'=>'smtp.gmail.com','port'=>465,'username'=>PressSubmissionNotifications::PRESS_SENDER,'password'=>'fake-only']]);
        $f=$this->fixture();
        $r=app(PressSubmissionNotifications::class)->processControlledTest($f,PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT,'verification');
        $this->assertSame('sent',$r['status']);
        Mail::assertSent(PressSubmissionNotice::class,fn($m)=>$m->hasFrom(PressSubmissionNotifications::PRESS_SENDER)&&$m->hasTo(PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT));
        $this->assertSame(Post::DARTH_VADER_EMAIL,config('mail.mailers.smtp.username'));
        $this->assertSame('smtp',config('mail.default'));
    }
    public function test_missing_or_mismatched_press_credentials_never_fall_back_to_robot(): void {
        Mail::fake();
        config(['cache.default'=>'array','mail.default'=>'smtp','mail.mailers.smtp.username'=>Post::DARTH_VADER_EMAIL,'press_submissions.notifications_test_recipient'=>null]);
        $f=$this->fixture();
        foreach([null,'press_notices'] as $mailer) {
            config(['press_submissions.mailer'=>$mailer,'press_submissions.smtp'=>['host'=>'smtp.gmail.com','port'=>465,'username'=>Post::DARTH_VADER_EMAIL,'password'=>'fake-only']]);
            $r=app(PressSubmissionNotifications::class)->processControlledTest($f,PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT,'verification');
            $this->assertSame('mailer_identity_mismatch',$r['status']);
            $this->assertNull($f->fresh()->verification_sent_at);
            $this->assertNull($f->fresh()->mail_state);
        }
        Mail::assertNothingSent();
    }
}
