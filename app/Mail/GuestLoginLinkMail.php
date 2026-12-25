<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Lien personnel « Mon carnet », envoyé immédiatement (pas de file d'attente). */
class GuestLoginLinkMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly string $url, public readonly int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Votre lien pour Mon carnet — L’Entre-Temps');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.guest-login-link-text', view: 'mail.guest-login-link');
    }
}
