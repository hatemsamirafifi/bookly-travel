<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class BookingMessageReceivedMail extends Mailable
{
    private const COPY = [
        'en' => ['New message about your Bookly booking', 'You have a new message about one of your Bookly bookings.', 'View booking'],
        'es' => ['Nuevo mensaje sobre tu reserva de Bookly', 'Tienes un nuevo mensaje sobre una de tus reservas de Bookly.', 'Ver reserva'],
        'it' => ['Nuovo messaggio sulla tua prenotazione Bookly', 'Hai un nuovo messaggio su una delle tue prenotazioni Bookly.', 'Visualizza prenotazione'],
    ];

    private readonly string $language;

    public function __construct(private readonly string $reference, private readonly string $kind, string $language)
    {
        $this->language = array_key_exists($language, self::COPY) ? $language : 'en';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::COPY[$this->language][0]);
    }

    public function content(): Content
    {
        $destination = $this->kind === 'supplier' ? '/partner/bookings/' : '/my-bookings/';
        $url = rtrim((string) config('app.url'), '/') . '/' . $this->language . $destination
            . rawurlencode($this->reference) . '#booking-conversation';

        return new Content(view: 'emails.booking.message-received', with: [
            'language' => $this->language,
            'intro' => self::COPY[$this->language][1],
            'label' => self::COPY[$this->language][2],
            'bookingUrl' => $url,
        ]);
    }
}
