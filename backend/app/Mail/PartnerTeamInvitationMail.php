<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Queued localized invitation email for partner team staff (Spec 031, E1-T06).
 *
 * Accepts only primitive values so neither Eloquent models nor token hashes
 * are serialized onto the queue payload.
 */
class PartnerTeamInvitationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public string $mailLocale;

    public function __construct(
        public string $companyName,
        public string $inviterName,
        public string $proposedRole,
        public string $acceptUrl,
        public string $expiresAtFormatted,
        string $mailLocale = 'en',
    ) {
        $this->mailLocale = in_array($mailLocale, ['en', 'es', 'it'], true) ? $mailLocale : 'en';
        $this->locale = $this->mailLocale;
    }

    public function envelope(): Envelope
    {
        $subjects = [
            'en' => "You are invited to join {$this->companyName}'s team on Bookly",
            'es' => "Estás invitado a unirte al equipo de {$this->companyName} en Bookly",
            'it' => "Sei invitato a unirti al team di {$this->companyName} su Bookly",
        ];

        return new Envelope(
            subject: $subjects[$this->mailLocale] ?? $subjects['en'],
        );
    }

    public function content(): Content
    {
        $locale = in_array($this->mailLocale, ['en', 'es', 'it'], true) ? $this->mailLocale : 'en';

        return new Content(
            view: "emails.partner.team-invitation.{$locale}",
            with: [
                'companyName' => $this->companyName,
                'inviterName' => $this->inviterName,
                'roleLabel' => self::roleLabel($this->proposedRole, $locale),
                'acceptUrl' => $this->acceptUrl,
                'expiresAt' => $this->expiresAtFormatted,
            ],
        );
    }

    public static function roleLabel(string $role, string $locale): string
    {
        $labels = [
            'en' => [
                'catalog' => 'Catalog Manager',
                'booking' => 'Booking Specialist',
                'finance' => 'Finance Viewer',
                'marketing' => 'Marketing Manager',
                'read_only' => 'Read-Only Member',
            ],
            'es' => [
                'catalog' => 'Gestor de Catálogo',
                'booking' => 'Especialista en Reservas',
                'finance' => 'Visor Financiero',
                'marketing' => 'Gestor de Marketing',
                'read_only' => 'Miembro de Solo Lectura',
            ],
            'it' => [
                'catalog' => 'Gestore Catalogo',
                'booking' => 'Specialista Prenotazioni',
                'finance' => 'Lettore Finanza',
                'marketing' => 'Gestore Marketing',
                'read_only' => 'Membro in Sola Lettura',
            ],
        ];

        return $labels[$locale][$role] ?? $labels['en'][$role] ?? $role;
    }
}
