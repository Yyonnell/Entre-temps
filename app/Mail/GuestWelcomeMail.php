<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Seul e-mail de l'inscription à Mon carnet (décision 0056) : il confirme l'adresse et ouvre la carte, avec un seul
 * lien. Le prénom saisi n'y figure pas : l'adresse n'est pas encore confirmée et ce texte serait libre.
 */
class GuestWelcomeMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly string $url, public readonly int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Bienvenue dans Mon carnet — L’Entre-Temps');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.guest-welcome-text', view: 'mail.guest-welcome');
    }
}
