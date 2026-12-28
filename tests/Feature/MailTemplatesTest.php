<?php

namespace Tests\Feature;

use App\Mail\GuestHostLinkMail;
use App\Mail\GuestLoginLinkMail;
use App\Mail\GuestWelcomeMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Style commun des e-mails et aperçus (décision 0058). */
class MailTemplatesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{class-string<Mailable>}> */
    public static function mails(): array
    {
        return ['bienvenue' => [GuestWelcomeMail::class], 'mot de passe' => [GuestLoginLinkMail::class], 'lien d’un hôte' => [GuestHostLinkMail::class]];
    }

    /** @param class-string<Mailable> $class */
    #[DataProvider('mails')]
    public function test_every_mail_shares_the_charter_with_one_button_and_no_remote_content(string $class): void
    {
        $url = 'https://carte.test.invalid/#acces=exemple&carnet=fictif';
        $mail = $class === GuestWelcomeMail::class ? new GuestWelcomeMail($url) : new $class($url, 15);
        $html = $mail->render();

        $this->assertStringContainsString('L’harmonie des sens', $html);
        $this->assertStringContainsString('#19181C', $html);
        $this->assertStringContainsString('#FBF6EC', $html);
        $this->assertSame(1, substr_count($html, '<a '), 'un seul bouton');
        $this->assertStringContainsString('href="'.e($url).'"', $html);
        // Logo joint au message : aucune image distante, aucun suivi d'ouverture.
        $this->assertSame(1, preg_match_all('/<img [^>]*src="([^"]*)"/', $html, $m));
        $this->assertStringStartsWith('data:image/png', $m[1][0]);

        $mail->assertSeeInText($url, false);
        $mail->assertSeeInText('L’harmonie des sens', false);
        $mail->assertDontSeeInText('<', false);
    }

    public function test_previews_need_a_confirmed_admin_and_send_nothing(): void
    {
        Mail::fake();
        $this->get('/gestion/apercus-emails')->assertRedirect('/gestion/login');
        $this->get('/gestion/apercus-emails/bienvenue/html')->assertRedirect('/gestion/login');

        $this->actingAs($this->makeAdmin());
        $this->get('/gestion/apercus-emails')->assertOk()->assertSee('Bienvenue')->assertSee('Mot de passe oublié');
        $this->get('/gestion/apercus-emails/mot-de-passe/html')->assertOk()->assertSee('exemple-fictif')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'");
        $this->get('/gestion/apercus-emails/bienvenue/texte')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertDontSee('acces=');
        $this->get('/gestion/apercus-emails/inconnu/html')->assertNotFound();

        Mail::assertNothingSent();
        $this->assertDatabaseCount('guest_login_links', 0);
    }

    public function test_previews_do_not_exist_in_production(): void
    {
        $this->actingAs($this->makeAdmin());
        $this->app->detectEnvironment(fn () => 'production');
        $this->get('/gestion/apercus-emails')->assertNotFound();
        $this->get('/gestion/apercus-emails/bienvenue/html')->assertNotFound();
        $this->get('/gestion/parametres')->assertOk()->assertDontSee('apercus-emails', false);
    }
}
