<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Seul e-mail de l'inscription à Mon carnet (décision 0061) : informatif, sans aucun jeton d'accès. Le prénom
 * saisi n'y figure pas : l'adresse n'est pas prouvée et ce texte serait libre.
 */
class GuestWelcomeMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Bienvenue dans Mon carnet — L’Entre-Temps');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.guest-welcome-text', view: 'mail.guest-welcome');
    }
}
