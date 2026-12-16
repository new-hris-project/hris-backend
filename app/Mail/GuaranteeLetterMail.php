<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The email to a partner hotel with its Guarantee Letter. Not HRISEmail: that one is for employees and says "do not reply". */
class GuaranteeLetterMail extends Mailable
{
    use Queueable;

    /** @param array $letter DinasGlService::letter(), $rows label => text */
    public function __construct(public array $letter, public array $rows, private string $file)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(from: new Address((string) config('mail.from.address'), $this->letter['perusahaan']), subject: 'Guarantee Letter '.$this->letter['no_gl'].($this->letter['revisi'] > 0 ? ' (Revisi '.$this->letter['revisi'].')' : '').' - '.$this->letter['perusahaan']);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.guarantee-letter');
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromPath($this->file)->as('Guarantee Letter '.str_replace('/', '-', $this->letter['no_gl']).'.pdf')->withMime('application/pdf')];
    }
}
