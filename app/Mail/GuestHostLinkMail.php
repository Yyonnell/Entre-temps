<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Lien envoyé par un hôte depuis la gestion (décision 0064) : l'invité retrouve son carnet entier. */
class GuestHostLinkMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly string $url, public readonly int $hours) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Retrouve ton carnet — L’Entre-Temps');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.guest-host-link-text', view: 'mail.guest-host-link');
    }
}
